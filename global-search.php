<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const MATCH_PHRASE_SIZE = 4;

function respond(int $status, array $payload): never {
    http_response_code($status);
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        error_log('Tilik global-search response encoding failed: ' . json_last_error_msg());
        http_response_code(500);
        $json = '{"error":"Server gagal menyiapkan respons pencarian JSON."}';
    }
    echo $json;
    exit;
}

if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id'])) {
    respond(401, ['error' => 'Sesi login telah berakhir. Masuk kembali, lalu ulangi pencarian.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Metode tidak diizinkan.']);
}

$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
    respond(403, ['error' => 'Sesi keamanan tidak valid. Muat ulang halaman lalu coba lagi.']);
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
$text = is_array($input) ? trim((string)($input['text'] ?? '')) : '';
$queryOffset = is_array($input) ? ($input['query_offset'] ?? 0) : 0;
if (!is_int($queryOffset) || $queryOffset < 0) {
    respond(422, ['error' => 'Posisi batch pencarian tidak valid.']);
}
if (mb_strlen($text, 'UTF-8') < 80) {
    respond(422, ['error' => 'Masukkan naskah minimal 80 karakter untuk pencarian referensi.']);
}
if (mb_strlen($text, 'UTF-8') > 1000000) {
    respond(413, ['error' => 'Pencarian dibatasi maksimal 1.000.000 karakter per analisis.']);
}
set_time_limit(40);

function httpJson(string $url): ?array {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 3,
            'ignore_errors' => true,
            'header' => "User-Agent: TILIK-GlobalReference/1.0 (academic text discovery)\r\nAccept: application/json\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context);
    if (!is_string($body) || $body === '') return null;
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

function httpText(string $url, int $maxBytes): ?string {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => "User-Agent: TILIK-OpenAccessComparison/1.0\r\nAccept: application/json, application/xml, text/xml, text/html\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $stream = @fopen($url, 'rb', false, $context);
    if (!is_resource($stream)) return null;

    $body = stream_get_contents($stream, $maxBytes + 1);
    fclose($stream);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header, $match)) {
            $status = (int)$match[1];
        }
    }
    return $status >= 200 && $status < 300 && is_string($body) && strlen($body) <= $maxBytes
        ? $body
        : null;
}

function extractPmcFullText(string $xml): ?array {
    if (!preg_match('/<article\b/i', $xml)
        || !preg_match('/<body\b[^>]*>(.*?)(?:<\/body>|$)/si', $xml, $bodyMatch)) {
        return null;
    }

    preg_match('/<abstract\b[^>]*>(.*?)<\/abstract>/si', $xml, $abstractMatch);
    $toText = static function(string $fragment): string {
        $fragment = preg_replace_callback(
            '/<!\[CDATA\[(.*?)\]\]>/si',
            static fn(array $match): string => $match[1],
            $fragment
        ) ?? $fragment;
        $fragment = preg_replace('/<\/[^>]+>/u', ' ', $fragment) ?? $fragment;
        return plainText($fragment);
    };
    $abstract = $toText($abstractMatch[1] ?? '');
    $body = $toText($bodyMatch[1]);
    if (count(tokens($body)) < 20) return null;

    return ['abstract' => $abstract, 'body' => $body];
}

function httpJsonPost(string $url, array $payload, array $headers = []): ?array {
    $headerLines = array_merge([
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: TILIK-GlobalReference/1.0',
    ], $headers);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'timeout' => 4,
            'ignore_errors' => true,
            'header' => implode("\r\n", $headerLines),
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context);
    if (!is_string($body) || $body === '') return null;
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

function httpJsonBatch(array $requests): array {
    if (!function_exists('curl_multi_init')) {
        $responses = [];
        foreach ($requests as $key => $request) {
            $responses[$key] = ($request['method'] ?? 'GET') === 'POST'
                ? httpJsonPost($request['url'], $request['payload'], $request['headers'] ?? [])
                : httpJson($request['url']);
        }
        return $responses;
    }

    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $key => $request) {
        $handle = curl_init($request['url']);
        $headers = array_merge([
            'Accept: application/json',
            'User-Agent: TILIK-GlobalReference/1.0 (academic text discovery)',
        ], $request['headers'] ?? []);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (($request['method'] ?? 'GET') === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($request['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, $options);
        curl_multi_add_handle($multi, $handle);
        $handles[$key] = $handle;
    }

    $running = 0;
    do {
        $status = curl_multi_exec($multi, $running);
    } while ($status === CURLM_CALL_MULTI_PERFORM);
    while ($running > 0 && $status === CURLM_OK) {
        if (curl_multi_select($multi, 1.0) === -1) {
            usleep(100000);
        }
        do {
            $status = curl_multi_exec($multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);
    }

    $responses = [];
    foreach ($handles as $key => $handle) {
        $body = curl_multi_getcontent($handle);
        $httpStatus = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $data = is_string($body) && $body !== '' && curl_errno($handle) === 0 && $httpStatus >= 200 && $httpStatus < 300
            ? json_decode($body, true)
            : null;
        $responses[$key] = is_array($data) ? $data : null;
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $responses;
}

function plainText(?string $value): string {
    if (!$value) return '';
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}

function wikiArticleText(string $html): string {
    $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html) ?? $html;
    $html = preg_replace('~<br\b[^>]*>~i', "\n", $html) ?? $html;
    $html = preg_replace('~</(?:p|div|li|h[1-6]|tr|td|th|blockquote|section|article)\s*>~i', "\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\n[ \t]*/u', "\n", $text) ?? $text;
    $text = preg_replace('/\n{2,}/u', "\n", $text) ?? $text;
    return trim($text);
}

function tokens(string $text): array {
    preg_match_all(
        '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]\p{M}*|[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u',
        mb_strtolower($text, 'UTF-8'),
        $matches
    );
    return $matches[0];
}

function isUnspacedScriptToken(string $token): bool {
    return preg_match('/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]\p{M}*$/u', $token) === 1;
}

function words(string $text): array {
    $stop = array_flip([
        'yang','dan','atau','dari','untuk','dengan','pada','dalam','adalah','ini','itu','sebagai','oleh','akan','dapat',
        'di','ke','bahwa','terhadap','secara','para','saat','antara','serta','juga','namun','lebih','sebuah','suatu',
        'the','and','for','with','from','that','this','are','was','were','into','using','based','study','research',
        'of','in','on','to','is','by','as','an','be','it','at','or','if','not','we','they','their','these','those',
        'which','who','how','what','where','when','than','then','also','can','may','has','have','had','been','being',
        'our','your','its','paper','article'
    ]);
    $terms = array_filter(tokens($text), static function(string $word) use ($stop): bool {
        $isKoreanToken = preg_match('/\p{Hangul}/u', $word) === 1;
        return (mb_strlen($word, 'UTF-8') > 1 || isUnspacedScriptToken($word) || $isKoreanToken) && !isset($stop[$word]);
    });
    return array_values($terms);
}

function detectWikipediaLanguage(string $text): ?string {
    $letterCount = preg_match_all('/\p{L}/u', $text, $letters);
    if (!$letterCount) return null;
    $minimumScriptLetters = max(5, (int)ceil($letterCount * 0.12));
    $scriptPatterns = [
        'ja' => '/[\p{Hiragana}\p{Katakana}]/u',
        'ko' => '/\p{Hangul}/u',
        'zh' => '/\p{Han}/u',
        'th' => '/\p{Thai}/u',
        'lo' => '/\p{Lao}/u',
        'km' => '/\p{Khmer}/u',
        'my' => '/\p{Myanmar}/u',
        'bn' => '/\p{Bengali}/u',
        'hi' => '/\p{Devanagari}/u',
        'pa' => '/\p{Gurmukhi}/u',
        'gu' => '/\p{Gujarati}/u',
        'or' => '/\p{Oriya}/u',
        'ta' => '/\p{Tamil}/u',
        'te' => '/\p{Telugu}/u',
        'kn' => '/\p{Kannada}/u',
        'ml' => '/\p{Malayalam}/u',
        'si' => '/\p{Sinhala}/u',
        'he' => '/\p{Hebrew}/u',
        'el' => '/\p{Greek}/u',
        'hy' => '/\p{Armenian}/u',
        'ka' => '/\p{Georgian}/u',
        'am' => '/\p{Ethiopic}/u',
    ];
    foreach ($scriptPatterns as $language => $pattern) {
        if (preg_match_all($pattern, $text, $matches) >= $minimumScriptLetters) {
            return $language;
        }
    }

    $cyrillicCount = preg_match_all('/\p{Cyrillic}/u', $text, $cyrillic);
    if ($cyrillicCount >= $minimumScriptLetters) {
        if (preg_match('/[їєґ]/iu', $text)) return 'uk';
        if (preg_match('/ў/iu', $text)) return 'be';
        return 'ru';
    }

    $arabicCount = preg_match_all('/\p{Arabic}/u', $text, $arabic);
    if ($arabicCount >= $minimumScriptLetters) {
        if (preg_match('/[ٹڈڑںھ]/u', $text)) return 'ur';
        if (preg_match('/[پچژگ]/u', $text)) return 'fa';
        return 'ar';
    }

    $stopWords = [
        'id' => ['yang','dan','atau','dari','untuk','dengan','pada','dalam','adalah','ini','itu','sebagai','oleh','akan','dapat'],
        'en' => ['the','and','for','from','with','that','this','are','was','were','into','of','in','on','to','is','by','as'],
        'es' => ['el','la','los','las','de','del','que','y','en','para','con','por','una','un','como'],
        'fr' => ['le','la','les','de','des','du','et','en','pour','dans','une','un','que','avec'],
        'de' => ['der','die','das','und','ist','mit','für','von','den','ein','eine','im','zu','auf'],
        'pt' => ['o','a','os','as','de','do','da','que','e','em','para','com','uma','um'],
        'it' => ['il','la','gli','di','che','del','della','per','con','una','un','sono'],
        'nl' => ['de','het','een','van','en','voor','met','is','dat','die','op','aan'],
        'tr' => ['bir','ve','ile','için','bu','da','de','olarak','olan','çok','gibi'],
        'vi' => ['và','của','trong','là','được','cho','với','các','một','những','này'],
        'pl' => ['i','w','na','jest','że','do','się','z','po','dla','nie'],
        'sv' => ['och','att','det','som','för','på','en','ett','av','är'],
        'da' => ['og','det','som','for','med','til','af','på','er','en'],
        'no' => ['og','det','som','for','med','til','av','er','en','et'],
        'fi' => ['ja','on','että','se','kun','ovat','oli','myös','ei','kanssa'],
        'ro' => ['și','de','la','în','care','pentru','cu','este','un','o'],
        'cs' => ['a','je','v','na','se','pro','že','jako','do','z'],
        'hu' => ['és','a','az','hogy','van','nem','mint','egy','is','meg'],
        'ca' => ['el','la','els','les','de','del','que','i','en','per','amb'],
    ];
    $scores = array_fill_keys(array_keys($stopWords), 0);
    foreach (tokens($text) as $word) {
        foreach ($stopWords as $language => $languageWords) {
            if (in_array($word, $languageWords, true)) $scores[$language]++;
        }
    }
    arsort($scores);
    $rankedScores = array_values($scores);
    $bestLanguage = array_key_first($scores);
    $secondScore = $rankedScores[1] ?? 0;
    return $scores[$bestLanguage] >= 3 && $scores[$bestLanguage] - $secondScore >= 2
        ? $bestLanguage
        : null;
}

function analysisText(string $text): string {
    $headingPattern = '/^\s*(?:daftar\s+(?:pustaka|referensi|rujukan)|referensi|rujukan|references|bibliography)\s*:?\s*$/imu';
    if (preg_match_all($headingPattern, $text, $headings, PREG_OFFSET_CAPTURE) && $headings[0]) {
        $lastHeading = $headings[0][count($headings[0]) - 1];
        $text = substr($text, 0, $lastHeading[1]);
    }

    $withoutQuotes = preg_replace('/“[^”]*”|„[^“]*“|«[^»]*»|"[^"]*"|^\s*>[^\r\n]*$/mu', ' ', $text);
    return is_string($withoutQuotes) ? $withoutQuotes : $text;
}

function makeQuery(array $terms, array $documentFrequencies, int $chunkCount): string {
    $frequencies = [];
    foreach ($terms as $position => $term) {
        if (!isset($frequencies[$term])) {
            $frequencies[$term] = ['count' => 0, 'position' => $position];
        }
        $frequencies[$term]['count']++;
    }

    $rankedTerms = [];
    foreach ($frequencies as $term => $frequency) {
        $documentFrequency = $documentFrequencies[$term] ?? 0;
        $specificity = log(($chunkCount + 1) / ($documentFrequency + 1));
        $rankedTerms[] = [
            'term' => (string)$term,
            'position' => $frequency['position'],
            'score' => log(1 + $frequency['count']) * (1 + $specificity),
        ];
    }
    usort($rankedTerms, static function(array $left, array $right): int {
        return ($right['score'] <=> $left['score']) ?: ($left['position'] <=> $right['position']);
    });

    $selectedTerms = array_slice($rankedTerms, 0, 8);
    usort($selectedTerms, static fn(array $left, array $right): int => $left['position'] <=> $right['position']);
    $queryParts = [];
    $previousPosition = null;
    $previousWasUnspaced = false;
    foreach ($selectedTerms as $selectedTerm) {
        $position = $selectedTerm['position'];
        $isUnspaced = isUnspacedScriptToken($selectedTerm['term']);
        if ($isUnspaced && $previousWasUnspaced && $position === $previousPosition + 1) {
            $queryParts[count($queryParts) - 1] .= $selectedTerm['term'];
        } else {
            $queryParts[] = $selectedTerm['term'];
        }
        $previousPosition = $position;
        $previousWasUnspaced = $isUnspaced;
    }
    return implode(' ', $queryParts);
}

function makeExactPhraseQuery(array $tokens, array $documentFrequencies, int $chunkCount): array {
    $windowSize = MATCH_PHRASE_SIZE;
    $bestQuery = '';
    $bestScore = -1.0;
    for ($start = 0; $start <= count($tokens) - $windowSize; $start++) {
        $window = array_slice($tokens, $start, $windowSize);
        $significantCount = 0;
        $score = 0.0;
        foreach (array_unique($window) as $word) {
            if (!isset($documentFrequencies[$word])) {
                continue;
            }
            $significantCount++;
            $frequency = $documentFrequencies[$word];
            $score += log(($chunkCount + 1) / ($frequency + 1));
        }
        if ($significantCount < 3) {
            continue;
        }

        if ($score > $bestScore) {
            $bestScore = $score;
            $separator = count(array_filter($window, 'isUnspacedScriptToken')) === count($window) ? '' : ' ';
            $bestQuery = '"' . implode($separator, $window) . '"';
        }
    }

    return ['query' => $bestQuery, 'score' => $bestScore];
}

function makeSearchQueries(string $text): array {
    $searchTerms = words($text);
    $chunks = array_chunk($searchTerms, 900);
    $totalChunks = count($chunks);
    $chunkIndexes = $totalChunks > 0 ? range(0, $totalChunks - 1) : [];

    $documentFrequencies = [];
    foreach ($chunks as $chunk) {
        foreach (array_unique($chunk) as $term) {
            $documentFrequencies[$term] = ($documentFrequencies[$term] ?? 0) + 1;
        }
    }

    $exactPhrasesByChunk = [];
    $rawChunks = array_chunk(tokens($text), 900);
    foreach ($rawChunks as $rawChunkIndex => $rawChunk) {
        $chunkIndex = min(
            $totalChunks - 1,
            (int)floor(($rawChunkIndex * $totalChunks) / count($rawChunks))
        );
        $phrase = makeExactPhraseQuery($rawChunk, $documentFrequencies, $totalChunks);
        if ($phrase['query'] !== ''
            && (!isset($exactPhrasesByChunk[$chunkIndex])
                || $phrase['score'] > $exactPhrasesByChunk[$chunkIndex]['score'])) {
            $exactPhrasesByChunk[$chunkIndex] = $phrase;
        }
    }

    $queries = [];
    foreach ($chunkIndexes as $chunkIndex) {
        $query = makeQuery($chunks[$chunkIndex], $documentFrequencies, $totalChunks);
        if ($query === '') continue;
        if (isset($exactPhrasesByChunk[$chunkIndex])) {
            $query = $exactPhrasesByChunk[$chunkIndex]['query'] . ' ' . $query;
        }
        $key = mb_strtolower($query, 'UTF-8');
        if (!isset($queries[$key])) {
            $queries[$key] = ['query' => $query, 'sections' => []];
        }
        $queries[$key]['sections'][] = $chunkIndex + 1;
    }

    return [
        'queries' => array_values($queries),
        'total_chunks' => $totalChunks,
        'searched_chunks' => count($chunkIndexes),
    ];
}

function spreadQueriesAcrossDocument(array $queries, int $batchSize): array {
    if (count($queries) <= $batchSize) return $queries;

    $groups = array_chunk($queries, (int)ceil(count($queries) / $batchSize));
    $spread = [];
    for ($index = 0; ; $index++) {
        $added = false;
        foreach ($groups as $group) {
            if (isset($group[$index])) {
                $spread[] = $group[$index];
                $added = true;
            }
        }
        if (!$added) break;
    }
    return $spread;
}

function compareSource(string ...$segments): array {
    $documentShingles = $GLOBALS['tilik_document_shingles'];
    $documentWordCount = $GLOBALS['tilik_document_word_count'];
    if (count($documentShingles) === 0 || $documentWordCount === 0) {
        return ['score' => 0.0, 'phrases' => []];
    }
    $sourceShingles = [];
    foreach ($segments as $segment) {
        $sourceWords = tokens($segment);
        for ($i = 0; $i <= count($sourceWords) - MATCH_PHRASE_SIZE; $i++) {
            $shingle = implode(' ', array_slice($sourceWords, $i, MATCH_PHRASE_SIZE));
            if (isset($documentShingles[$shingle])) $sourceShingles[$shingle] = true;
        }
    }
    $phrases = array_keys($sourceShingles);
    $coveredWords = [];
    foreach ($phrases as $phrase) {
        foreach ($documentShingles[$phrase] as $position) {
            for ($word = $position; $word < $position + MATCH_PHRASE_SIZE; $word++) {
                $coveredWords[$word] = true;
            }
        }
    }
    return [
        'score' => round((count($coveredWords) / $documentWordCount) * 100, 1),
        'phrases' => $phrases,
    ];
}

function addResult(array &$results, string $provider, mixed $title, mixed $url, mixed $description = '', mixed $author = '', mixed $year = '', string $kind = 'Halaman sumber', array $sections = [], string $pmcid = ''): void {
    $title = plainText((string)$title);
    $url = trim((string)$url);
    if ($title === '' || $url === '' || !preg_match('~^https?://~i', $url)) return;
    $key = mb_strtolower($url);
    if (isset($results[$key])) {
        $results[$key]['sections'] = array_values(array_unique(array_merge($results[$key]['sections'], $sections)));
        $description = plainText((string)$description);
        if (mb_strlen($description, 'UTF-8') > mb_strlen($results[$key]['description'], 'UTF-8')) {
            $results[$key]['description'] = mb_substr($description, 0, 1400, 'UTF-8');
            $comparison = compareSource($results[$key]['title'], $results[$key]['description']);
            $results[$key]['match_score'] = $comparison['score'];
            $results[$key]['matched_phrases'] = $comparison['phrases'];
        }
        if (preg_match('/^PMC\d+$/i', $pmcid)) {
            $results[$key]['pmcid'] = strtoupper($pmcid);
        }
        return;
    }
    $description = mb_substr(plainText((string)$description), 0, 1400, 'UTF-8');
    $comparison = compareSource($title, $description);
    $results[$key] = [
        'provider' => $provider,
        'title' => mb_substr($title, 0, 300),
        'url' => $url,
        'description' => $description,
        'author' => mb_substr(plainText((string)$author), 0, 180),
        'year' => (string)$year,
        'kind' => $kind,
        'sections' => $sections,
        'match_score' => $comparison['score'],
        'matched_phrases' => $comparison['phrases'],
        'pmcid' => preg_match('/^PMC\d+$/i', $pmcid) ? strtoupper($pmcid) : '',
        'comparison_scope' => 'excerpt',
    ];
}

$analysisText = analysisText($text);
$excludedWords = max(0, count(tokens($text)) - count(tokens($analysisText)));
$detectedWikipediaLanguage = detectWikipediaLanguage($analysisText);
$wikiLanguages = array_values(array_unique([$detectedWikipediaLanguage ?? 'id', 'en']));
$documentWords = tokens($analysisText);
$GLOBALS['tilik_document_word_count'] = count($documentWords);
$GLOBALS['tilik_document_shingles'] = [];
for ($i = 0; $i <= count($documentWords) - MATCH_PHRASE_SIZE; $i++) {
    $shingle = implode(' ', array_slice($documentWords, $i, MATCH_PHRASE_SIZE));
    $GLOBALS['tilik_document_shingles'][$shingle][] = $i;
}
$searchPlan = makeSearchQueries($analysisText);
$searchPlan['queries'] = spreadQueriesAcrossDocument($searchPlan['queries'], 6);
if (count($searchPlan['queries']) === 0 || count($GLOBALS['tilik_document_shingles']) === 0) {
    respond(422, ['error' => 'Isi naskah utama tidak cukup untuk membentuk kata kunci dan rangkaian pembanding setelah daftar pustaka/kutipan dikecualikan.']);
}
$maxQueriesPerRequest = function_exists('curl_multi_init') ? 6 : 1;
if ($queryOffset >= count($searchPlan['queries'])) {
    respond(422, ['error' => 'Tidak ada kueri tersisa pada posisi batch ini.']);
}
$queryBatch = array_slice($searchPlan['queries'], $queryOffset, $maxQueriesPerRequest);
$wikiCandidates = array_fill_keys($wikiLanguages, []);
$batchSections = [];
foreach ($queryBatch as $queryPlan) {
    $batchSections = array_merge($batchSections, $queryPlan['sections']);
}
$batchSections = array_values(array_unique($batchSections));

$results = [];
$tavilyKey = getenv('TAVILY_API_KEY') ?: '';
$errors = [];
if ($detectedWikipediaLanguage === null) {
    $errors['Wikipedia language'] = 'Bahasa naskah tidak dapat dikenali dengan yakin; Wikipedia Indonesia dan Inggris dicari sebagai fallback.';
}
if (!function_exists('curl_multi_init')) {
    $errors['connection'] = 'Ekstensi cURL Multi tidak tersedia; pencarian beberapa bagian akan berjalan berurutan dan lebih lambat.';
}
if ($tavilyKey === '') {
    $errors['Tavily'] = 'Pencarian website umum belum diaktifkan. Isi TAVILY_API_KEY untuk menambahkan hasil web lintas situs.';
}

foreach ($queryBatch as $queryPlan) {
    $query = $queryPlan['query'];
    $q = rawurlencode($query);
    $sections = $queryPlan['sections'];
    $requests = [
        'openAlex' => [
            'url' => "https://api.openalex.org/works?search={$q}&per-page=8&select=id,doi,title,publication_year,authorships,abstract_inverted_index,primary_location",
        ],
        'crossref' => [
            'url' => "https://api.crossref.org/works?query.bibliographic={$q}&rows=8",
        ],
        'semantic' => [
            'url' => "https://api.semanticscholar.org/graph/v1/paper/search?query={$q}&limit=8&fields=title,year,url,abstract,authors,externalIds",
        ],
        'books' => [
            'url' => "https://openlibrary.org/search.json?q={$q}&limit=6",
        ],
        'googleBooks' => [
            'url' => "https://www.googleapis.com/books/v1/volumes?q={$q}&maxResults=6",
        ],
        'epmc' => [
            'url' => "https://www.ebi.ac.uk/europepmc/webservices/rest/search?query={$q}&format=json&pageSize=6",
        ],
    ];
    foreach ($wikiLanguages as $language) {
        $requests['wiki' . $language] = [
            'url' => "https://{$language}.wikipedia.org/w/api.php?action=query&list=search&srsearch={$q}&srlimit=10&format=json",
        ];
    }
    if ($tavilyKey !== '') {
        $requests['tavily'] = [
            'url' => 'https://api.tavily.com/search',
            'method' => 'POST',
            'payload' => [
                'query' => $query,
                'topic' => 'general',
                'search_depth' => 'basic',
                'max_results' => 8,
                'include_answer' => false,
                'include_raw_content' => false,
            ],
            'headers' => ['Authorization: Bearer ' . $tavilyKey],
        ];
    }

    $responses = httpJsonBatch($requests);
    $openAlex = $responses['openAlex'] ?? null;
    if (isset($openAlex['results']) && is_array($openAlex['results'])) {
        foreach ($openAlex['results'] as $item) {
            $abstract = '';
            if (is_array($item['abstract_inverted_index'] ?? null)) {
                $positions = [];
                foreach ($item['abstract_inverted_index'] as $word => $indexes) {
                    foreach ($indexes as $index) $positions[(int)$index] = $word;
                }
                ksort($positions);
                $abstract = implode(' ', $positions);
            }
            $authors = [];
            foreach (array_slice($item['authorships'] ?? [], 0, 3) as $author) {
                $name = $author['author']['display_name'] ?? '';
                if ($name) $authors[] = $name;
            }
            $url = $item['doi'] ?? ($item['id'] ?? '');
            if (str_starts_with($url, 'https://doi.org/')) $link = $url;
            elseif (str_starts_with($url, 'http')) $link = $url;
            else $link = '';
            addResult($results, 'OpenAlex', $item['title'] ?? '', $link, $abstract, implode(', ', $authors), (string)($item['publication_year'] ?? ''), 'Karya ilmiah', $sections);
        }
    } else {
        $errors['OpenAlex'] = 'OpenAlex tidak merespons pada satu atau beberapa bagian.';
    }

    $crossref = $responses['crossref'] ?? null;
    if ($crossref === null || !isset($crossref['message']['items'])) {
        $errors['Crossref'] = 'Crossref tidak merespons pada satu atau beberapa bagian.';
    }
    foreach (($crossref['message']['items'] ?? []) as $item) {
        $title = $item['title'][0] ?? '';
        $abstract = plainText($item['abstract'] ?? '');
        $authors = [];
        foreach (array_slice($item['author'] ?? [], 0, 3) as $author) {
            $authors[] = trim(($author['given'] ?? '') . ' ' . ($author['family'] ?? ''));
        }
        $year = '';
        $dateParts = $item['published']['date-parts'][0] ?? $item['created']['date-parts'][0] ?? [];
        if (isset($dateParts[0])) $year = (string)$dateParts[0];
        $doi = $item['DOI'] ?? '';
        addResult($results, 'Crossref', $title, $doi ? 'https://doi.org/' . rawurlencode($doi) : ($item['URL'] ?? ''), $abstract, implode(', ', $authors), $year, 'Metadata publikasi', $sections);
    }

    $semantic = $responses['semantic'] ?? null;
    if ($semantic === null || !isset($semantic['data'])) {
        $errors['Semantic Scholar'] = 'Semantic Scholar tidak merespons pada satu atau beberapa bagian.';
    }
    foreach (($semantic['data'] ?? []) as $item) {
        $authors = [];
        foreach (array_slice($item['authors'] ?? [], 0, 3) as $author) $authors[] = $author['name'] ?? '';
        addResult($results, 'Semantic Scholar', $item['title'] ?? '', $item['url'] ?? '', $item['abstract'] ?? '', implode(', ', array_filter($authors)), (string)($item['year'] ?? ''), 'Penelitian', $sections);
    }

    foreach ($wikiLanguages as $language) {
        $responseKey = 'wiki' . $language;
        $wiki = $responses[$responseKey] ?? null;
        if ($wiki === null || !isset($wiki['query']['search'])) {
            $errors["Wikipedia ($language)"] = "Wikipedia bahasa $language tidak merespons pada satu atau beberapa bagian.";
            continue;
        }
        foreach ($wiki['query']['search'] as $item) {
            $title = $item['title'] ?? '';
            $pageId = (string)($item['pageid'] ?? '');
            if ($title === '' || !preg_match('/^\d+$/', $pageId)) continue;

            $url = "https://{$language}.wikipedia.org/wiki/" . str_replace('%20', '_', rawurlencode($title));
            $provider = $language === 'id' ? 'Wikipedia (Indonesia)' : 'Wikipedia (' . $language . ')';
            addResult($results, $provider, $title, $url, $item['snippet'] ?? '', '', '', 'Artikel ensiklopedia', $sections);
            if (!isset($wikiCandidates[$language][$pageId])) {
                $wikiCandidates[$language][$pageId] = ['url' => $url];
            }
        }
    }

    $books = $responses['books'] ?? null;
    if ($books === null || !isset($books['docs'])) {
        $errors['Open Library'] = 'Open Library tidak merespons pada satu atau beberapa bagian.';
    }
    foreach (($books['docs'] ?? []) as $item) {
        $title = $item['title'] ?? '';
        $author = implode(', ', array_slice($item['author_name'] ?? [], 0, 3));
        $year = (string)($item['first_publish_year'] ?? '');
        $key = $item['key'] ?? '';
        addResult($results, 'Open Library', $title, $key ? 'https://openlibrary.org' . $key : '', '', $author, $year, 'Katalog buku', $sections);
    }

    $googleBooks = $responses['googleBooks'] ?? null;
    if ($googleBooks === null || !isset($googleBooks['items'])) {
        $errors['Google Books'] = 'Google Books tidak merespons pada satu atau beberapa bagian.';
    }
    foreach (($googleBooks['items'] ?? []) as $item) {
        $info = $item['volumeInfo'] ?? [];
        addResult($results, 'Google Books', $info['title'] ?? '', $info['infoLink'] ?? '', $info['description'] ?? '', implode(', ', array_slice($info['authors'] ?? [], 0, 3)), substr((string)($info['publishedDate'] ?? ''), 0, 4), 'Buku', $sections);
    }

    $epmc = $responses['epmc'] ?? null;
    if ($epmc === null || !isset($epmc['resultList']['result'])) {
        $errors['Europe PMC'] = 'Europe PMC tidak merespons pada satu atau beberapa bagian.';
    }
    foreach (($epmc['resultList']['result'] ?? []) as $item) {
        $id = $item['id'] ?? '';
        $url = !empty($item['pmcid']) ? 'https://europepmc.org/articles/' . rawurlencode($item['pmcid']) :
            (!empty($item['doi']) ? 'https://doi.org/' . rawurlencode($item['doi']) : ($id ? 'https://europepmc.org/article/MED/' . rawurlencode($id) : ''));
        $pmcid = ($item['isOpenAccess'] ?? '') === 'Y' ? (string)($item['pmcid'] ?? '') : '';
        addResult($results, 'Europe PMC', $item['title'] ?? '', $url, $item['abstractText'] ?? '', $item['authorString'] ?? '', (string)($item['pubYear'] ?? ''), 'Artikel ilmiah', $sections, $pmcid);
    }

    if ($tavilyKey !== '') {
        $web = $responses['tavily'] ?? null;
        if ($web === null || !isset($web['results'])) {
            $errors['Tavily'] = 'Pencarian website Tavily tidak merespons pada satu atau beberapa bagian.';
        }
        foreach (($web['results'] ?? []) as $item) {
            addResult($results, 'Web Search (Tavily)', $item['title'] ?? '', $item['url'] ?? '',
                $item['content'] ?? '', '', '', 'Halaman website', $sections);
        }
    }
}

$wikiTextWarnings = [];
foreach ($wikiCandidates as $language => $candidates) {
    $candidateScores = [];
    foreach ($candidates as $pageId => $candidate) {
        $resultKey = mb_strtolower($candidate['url']);
        $candidateScores[$pageId] = $results[$resultKey]['match_score'] ?? 0;
    }
    arsort($candidateScores);

    foreach (array_slice(array_keys($candidateScores), 0, 2) as $pageId) {
        $candidate = $candidates[$pageId];
        $url = "https://{$language}.wikipedia.org/w/api.php?action=parse&pageid="
            . rawurlencode((string)$pageId) . '&prop=text&format=json';
        $responseBody = httpText($url, 500000);
        $payload = is_string($responseBody) ? json_decode($responseBody, true) : null;
        $html = $payload['parse']['text']['*'] ?? null;
        if (!is_string($html)) {
            $wikiTextWarnings[$language] = true;
            continue;
        }

        $articleText = analysisText(wikiArticleText($html));
        if (count(tokens($articleText)) < 20) {
            $wikiTextWarnings[$language] = true;
            continue;
        }

        $resultKey = mb_strtolower($candidate['url']);
        if (!isset($results[$resultKey])) continue;
        $comparison = compareSource($results[$resultKey]['title'], $articleText);
        $results[$resultKey]['match_score'] = $comparison['score'];
        $results[$resultKey]['matched_phrases'] = $comparison['phrases'];
        $results[$resultKey]['comparison_scope'] = 'wikipedia_article';
    }
}
foreach (array_keys($wikiTextWarnings) as $language) {
    $errors["Wikipedia ($language)"] = "Sebagian teks artikel Wikipedia ($language) tidak dapat diambil; hasilnya hanya memakai cuplikan.";
}

$fullTextCandidates = [];
foreach ($results as $key => $result) {
    if (preg_match('/^PMC\d+$/i', $result['pmcid'] ?? '')) {
        $fullTextCandidates[$key] = $result['match_score'];
    }
}
arsort($fullTextCandidates);
foreach (array_slice(array_keys($fullTextCandidates), 0, 2) as $key) {
    $pmcid = $results[$key]['pmcid'];
    $xml = httpText(
        'https://www.ebi.ac.uk/europepmc/webservices/rest/' . rawurlencode($pmcid) . '/fullTextXML',
        2000000
    );
    if ($xml === null) continue;

    $fullText = extractPmcFullText($xml);
    if ($fullText === null) continue;

    $comparison = compareSource(
        $results[$key]['title'],
        $fullText['abstract'],
        $fullText['body']
    );
    $results[$key]['match_score'] = $comparison['score'];
    $results[$key]['matched_phrases'] = $comparison['phrases'];
    $results[$key]['comparison_scope'] = 'open_access_full_text';
}

$totalSourceCount = count($results);
$matchedPhraseCounts = [];
foreach ($results as $result) {
    foreach ($result['matched_phrases'] as $phrase) {
        $matchedPhraseCounts[$phrase] = ($matchedPhraseCounts[$phrase] ?? 0) + 1;
    }
}
$overallCoveredWords = [];
foreach (array_keys($matchedPhraseCounts) as $phrase) {
    foreach ($GLOBALS['tilik_document_shingles'][$phrase] as $position) {
        for ($word = $position; $word < $position + MATCH_PHRASE_SIZE; $word++) {
            $overallCoveredWords[$word] = true;
        }
    }
}
$overallSimilarity = round(
    (count($overallCoveredWords) / $GLOBALS['tilik_document_word_count']) * 100,
    1
);
arsort($matchedPhraseCounts);
$overallMatchedPhrases = array_keys($matchedPhraseCounts);
$results = array_values($results);
usort($results, static function(array $a, array $b): int {
    return $b['match_score'] <=> $a['match_score'];
});
$displayedResults = $results;
foreach ($displayedResults as &$result) {
    $result['all_matched_phrases'] = $result['matched_phrases'];
    $result['matched_phrases'] = array_slice($result['matched_phrases'], 0, 12);
}
unset($result);
respond(200, [
    'queries' => $queryBatch,
    'query_offset' => $queryOffset,
    'processed_queries' => count($queryBatch),
    'query_count' => count($searchPlan['queries']),
    'total_chunks' => $searchPlan['total_chunks'],
    'searched_chunks' => count($batchSections),
    'search_coverage' => $searchPlan['total_chunks'] > 0
        ? round((count($batchSections) / $searchPlan['total_chunks']) * 100, 1)
        : 0.0,
    'count' => $totalSourceCount,
    'displayed_count' => count($displayedResults),
    'overall_similarity' => $overallSimilarity,
    'excluded_words' => $excludedWords,
    'matched_phrases' => $overallMatchedPhrases,
    'sources' => $displayedResults,
    'providers' => [
        'OpenAlex', 'Crossref', 'Semantic Scholar',
        'Wikipedia (' . implode(', ', $wikiLanguages) . ')',
        'Open Library', 'Google Books', 'Europe PMC', 'Web Search (Tavily, jika API key tersedia)'
    ],
    'warnings' => array_values($errors),
    'notice' => 'Pencarian daring dibatasi sekitar dua menit; naskah panjang dapat menghasilkan cakupan dan skor parsial. Kueri disebarkan ke bagian-bagian naskah agar pencarian terbatas tetap memeriksa isi secara merata. Skor membandingkan isi utama dengan teks artikel Wikipedia yang berhasil diambil, teks penuh open-access Europe PMC/PMC, atau abstrak/cuplikannya bila teks artikel tidak tersedia. Skor 100% berarti seluruh posisi unit teks isi utama tercakup oleh kecocokan empat unit berurutan pada teks pembanding. Unit berupa kata untuk bahasa yang memisahkan kata dengan spasi; pada beberapa aksara tanpa pemisah kata, unit berupa karakter sehingga akurasinya terbatas. Deteksi bahasa Wikipedia bersifat perkiraan. Daftar pustaka, kutipan yang dikenali, serta sumber yang tidak terindeks atau tidak dapat diakses tidak dihitung. Hasil bukan pemeriksaan seluruh internet atau skor resmi Turnitin.',
]);
