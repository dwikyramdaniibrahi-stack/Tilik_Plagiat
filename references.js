/*
 * Tilik — Verifikasi referensi resmi
 *
 * Alur:
 *  1. Daftar pustaka diambil dari naskah (atau ditempel manual).
 *  2. Tiap entri dicocokkan ke basis data resmi: Crossref (registri DOI) lalu OpenAlex.
 *  3. Abstrak resmi yang ditemukan dibandingkan dengan isi naskah (rangkaian 4 unit teks berurutan,
 *     sama seperti pemeriksa kemiripan utama).
 *
 * Privasi: hanya judul/DOI/kutipan pada daftar pustaka yang dikirim ke Crossref dan OpenAlex.
 * Isi naskah tidak pernah dikirim; perbandingan dilakukan di browser.
 *
 * Bergantung pada script.js: MATCH_PHRASE_SIZE, getWords, getShingles, getDocumentText.
 */
(() => {
    'use strict';

    const CROSSREF_URL = 'https://api.crossref.org/works';
    const OPENALEX_URL = 'https://api.openalex.org/works';
    const MAX_REFERENCES = 60;
    const CONCURRENCY = 3;
    const REQUEST_TIMEOUT_MS = 15000;
    const MIN_ABSTRACT_WORDS = 20;
    const VERIFIED_THRESHOLD = 0.85;
    const POSSIBLE_THRESHOLD = 0.6;

    const listInput = document.querySelector('#refListText');
    const extractButton = document.querySelector('#refExtractButton');
    const verifyButton = document.querySelector('#refVerifyButton');
    const statusLine = document.querySelector('#refStatus');
    const summaryBox = document.querySelector('#refSummary');
    const resultList = document.querySelector('#refResults');

    if (!listInput || !verifyButton) {
        return;
    }

    let lastVerification = null;

    /* ---------- Penguraian daftar pustaka ---------- */

    const HEADING_PATTERN = /^\s*(?:daftar\s+(?:pustaka|referensi|rujukan)|referensi|rujukan|references|bibliography)\s*:?\s*$/gim;

    function splitManuscript(text) {
        let lastMatch = null;
        for (const match of text.matchAll(HEADING_PATTERN)) {
            lastMatch = match;
        }
        if (!lastMatch) {
            return { body: text, references: '' };
        }
        return {
            body: text.slice(0, lastMatch.index),
            references: text.slice(lastMatch.index + lastMatch[0].length).trim()
        };
    }

    function startsNewEntry(line) {
        return /^(?:\[\d+\]|\d+[.)])\s+/.test(line)
            || /^\p{Lu}[\p{L}'’-]+(?:\s\p{Lu}[\p{L}'’-]+)?,\s*(?:\p{Lu}\.|\p{Lu}\p{L}+)/u.test(line);
    }

    function splitReferences(raw) {
        const entries = [];
        let current = '';
        const flush = () => {
            if (current.trim()) {
                entries.push(current.trim());
            }
            current = '';
        };

        for (const rawLine of raw.replace(/\r/g, '').split('\n')) {
            const line = rawLine.trim();
            if (!line) {
                flush();
                continue;
            }
            const currentLooksComplete = /(?:19|20)\d{2}[a-z]?/.test(current) && /[.\d/]$/.test(current);
            if (current && currentLooksComplete && startsNewEntry(line)) {
                flush();
            }
            current = current ? `${current} ${line}` : line;
        }
        flush();
        return entries;
    }

    function parseReference(entry) {
        const cleaned = entry.replace(/^(?:\[\d+\]|\d+[.)])\s+/, '').trim();
        const doiMatch = cleaned.match(/10\.\d{4,9}\/[^\s"<>]+/i);
        const doi = doiMatch ? doiMatch[0].replace(/[.,;)\]]+$/, '').toLowerCase() : null;
        const yearMatch = cleaned.match(/\(((?:19|20)\d{2})[a-z]?\)/) || cleaned.match(/\b((?:19|20)\d{2})\b/);
        const year = yearMatch ? Number(yearMatch[1]) : null;

        let title = null;
        const apaMatch = cleaned.match(/\((?:n\.d\.|(?:19|20)\d{2}[a-z]?)\)\.?\s*(.+?)[.?!](?:\s|$)/);
        const quotedMatch = cleaned.match(/["“”](.{15,}?)["“”]/);
        if (apaMatch && apaMatch[1].length >= 15) {
            title = apaMatch[1].trim();
        } else if (quotedMatch) {
            title = quotedMatch[1].trim();
        }

        const surnameMatch = cleaned.match(/^(\p{Lu}[\p{L}'’-]+)/u);
        return {
            raw: cleaned,
            doi,
            year,
            title,
            firstSurname: surnameMatch ? surnameMatch[1].toLocaleLowerCase('id') : null,
            query: (title && title.length >= 15 ? title : cleaned).slice(0, 300)
        };
    }

    /* ---------- Pemanggilan API resmi ---------- */

    async function fetchJson(url) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
        try {
            const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
            if (response.status === 404) {
                return null;
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            return await response.json();
        } finally {
            clearTimeout(timer);
        }
    }

    function stripMarkup(value) {
        return String(value || '')
            .replace(/<[^>]+>/g, ' ')
            .replace(/&amp;/g, '&')
            .replace(/&lt;/g, '<')
            .replace(/&gt;/g, '>')
            .replace(/&quot;/g, '"')
            .replace(/&#39;/g, "'")
            .replace(/\s+/g, ' ')
            .replace(/^\s*(?:abstract|abstrak)\s*[:.]?\s*/i, '')
            .trim();
    }

    function normalizeCrossref(item) {
        const dateParts = item.issued?.['date-parts']?.[0];
        return {
            source: 'Crossref',
            title: stripMarkup(item.title?.[0]),
            authors: (item.author || []).map((a) => [a.given, a.family].filter(Boolean).join(' ') || a.name || '').filter(Boolean),
            year: dateParts?.[0] || null,
            venue: stripMarkup(item['container-title']?.[0]),
            doi: item.DOI ? item.DOI.toLowerCase() : null,
            abstract: stripMarkup(item.abstract)
        };
    }

    function rebuildAbstract(index) {
        if (!index || typeof index !== 'object') {
            return '';
        }
        const slots = [];
        for (const [word, positions] of Object.entries(index)) {
            for (const position of positions) {
                slots[position] = word;
            }
        }
        return slots.filter((word) => word !== undefined).join(' ');
    }

    function normalizeOpenAlex(item) {
        return {
            source: 'OpenAlex',
            title: stripMarkup(item.title || item.display_name),
            authors: (item.authorships || []).map((a) => a.author?.display_name).filter(Boolean),
            year: item.publication_year || null,
            venue: stripMarkup(item.primary_location?.source?.display_name),
            doi: item.doi ? item.doi.replace(/^https?:\/\/doi\.org\//i, '').toLowerCase() : null,
            abstract: rebuildAbstract(item.abstract_inverted_index)
        };
    }

    async function searchCrossref(reference) {
        const select = 'DOI,title,author,issued,container-title,abstract';
        if (reference.doi) {
            const data = await fetchJson(`${CROSSREF_URL}/${encodeURI(reference.doi)}`);
            return data?.message ? [normalizeCrossref(data.message)] : [];
        }
        const url = `${CROSSREF_URL}?query.bibliographic=${encodeURIComponent(reference.query)}&rows=3&select=${select}`;
        const data = await fetchJson(url);
        return (data?.message?.items || []).map(normalizeCrossref);
    }

    async function searchOpenAlex(reference) {
        const select = 'doi,title,display_name,publication_year,authorships,primary_location,abstract_inverted_index';
        if (reference.doi) {
            const data = await fetchJson(`${OPENALEX_URL}/doi:${encodeURI(reference.doi)}?select=${select}`);
            return data ? [normalizeOpenAlex(data)] : [];
        }
        const url = `${OPENALEX_URL}?search=${encodeURIComponent(reference.query)}&per-page=3&select=${select}`;
        const data = await fetchJson(url);
        return (data?.results || []).map(normalizeOpenAlex);
    }

    /* ---------- Penilaian kecocokan ---------- */

    function titleCoverage(candidateTitle, entryWords) {
        const titleWords = getWords(candidateTitle).filter((word) => word.length > 2);
        if (titleWords.length === 0) {
            return 0;
        }
        const entrySet = new Set(entryWords);
        return titleWords.filter((word) => entrySet.has(word)).length / titleWords.length;
    }

    function scoreCandidate(reference, candidate) {
        const entryWords = getWords(reference.raw);
        let score = titleCoverage(candidate.title, entryWords);
        if (reference.year && candidate.year) {
            score += reference.year === candidate.year ? 0.05 : -0.1;
        }
        if (reference.firstSurname && candidate.authors.length) {
            const surnames = candidate.authors.map((name) => name.toLocaleLowerCase('id'));
            score += surnames.some((name) => name.includes(reference.firstSurname)) ? 0.05 : 0;
        }
        return Math.max(0, Math.min(1, score));
    }

    function pickBest(reference, candidates) {
        let best = null;
        for (const candidate of candidates) {
            if (!candidate.title) {
                continue;
            }
            const score = scoreCandidate(reference, candidate);
            if (!best || score > best.score) {
                best = { candidate, score };
            }
        }
        return best;
    }

    function classify(reference, best) {
        if (!best) {
            return 'notfound';
        }
        if (best.score >= VERIFIED_THRESHOLD) {
            return 'verified';
        }
        return best.score >= POSSIBLE_THRESHOLD ? 'possible' : 'notfound';
    }

    async function verifyReference(reference) {
        const attempts = [searchCrossref, searchOpenAlex];
        let best = null;
        let status = 'notfound';
        let networkFailures = 0;

        for (const search of attempts) {
            try {
                const found = pickBest(reference, await search(reference));
                if (found && (!best || found.score > best.score || (!best.candidate.abstract && found.candidate.abstract && found.score >= best.score - 0.05))) {
                    best = found;
                }
            } catch (error) {
                networkFailures += 1;
            }
            status = classify(reference, best);
            if (status === 'verified' && best.candidate.abstract) {
                break;
            }
        }

        // DOI valid tetapi judul pada daftar pustaka tidak sesuai dengan data resmi.
        if (reference.doi && best && status === 'verified' && reference.title && titleCoverage(best.candidate.title, getWords(reference.raw)) < 0.5) {
            status = 'possible';
        }
        if (!best && networkFailures === attempts.length) {
            status = 'error';
        }
        return { reference, status, match: best ? best.candidate : null, score: best ? best.score : 0 };
    }

    /* ---------- Perbandingan abstrak resmi dengan naskah ---------- */

    function sharedFragments(abstractWords, bodyShingles) {
        const fragments = [];
        let run = null;
        for (let index = 0; index <= abstractWords.length - MATCH_PHRASE_SIZE; index += 1) {
            const matches = bodyShingles.has(
                abstractWords.slice(index, index + MATCH_PHRASE_SIZE).join(' ')
            );
            if (matches) {
                if (run && index <= run.end) {
                    run.end = index + MATCH_PHRASE_SIZE;
                } else {
                    run = { start: index, end: index + MATCH_PHRASE_SIZE };
                    fragments.push(run);
                }
            }
        }
        return fragments
            .map((fragment) => abstractWords.slice(fragment.start, fragment.end).join(' '))
            .sort((a, b) => b.length - a.length);
    }

    function compareWithManuscript(result, bodyShingles) {
        const abstract = result.match?.abstract || '';
        const words = getWords(abstract);
        if (words.length < MIN_ABSTRACT_WORDS) {
            result.comparison = null;
            return;
        }
        const shingles = getShingles(words);
        const matched = shingles.filter((shingle) => bodyShingles.has(shingle)).length;
        result.comparison = {
            wordCount: words.length,
            matched,
            total: shingles.length,
            percent: Math.round((matched / shingles.length) * 100),
            fragments: sharedFragments(words, bodyShingles)
        };
    }

    function manuscriptCoverage(results, bodyShingleList) {
        const abstractShingles = new Set();
        for (const result of results) {
            const words = getWords(result.match?.abstract || '');
            if (words.length >= MIN_ABSTRACT_WORDS) {
                getShingles(words).forEach((shingle) => abstractShingles.add(shingle));
            }
        }
        if (bodyShingleList.length === 0 || abstractShingles.size === 0) {
            return null;
        }
        const matched = bodyShingleList.filter((shingle) => abstractShingles.has(shingle)).length;
        return { matched, total: bodyShingleList.length, percent: Math.round((matched / bodyShingleList.length) * 100) };
    }

    /* ---------- Tampilan ---------- */

    const STATUS_LABELS = {
        verified: 'Terverifikasi',
        possible: 'Mungkin cocok · periksa manual',
        notfound: 'Tidak ditemukan',
        error: 'Gagal menghubungi sumber resmi'
    };

    function setStatus(message, isError = false) {
        statusLine.textContent = message;
        statusLine.classList.toggle('error', isError);
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function renderResult(result, index) {
        const item = element('li', `ref-item ref-${result.status}`);
        const head = element('div', 'ref-item-head');
        head.append(element('span', 'ref-number', String(index + 1).padStart(2, '0')));
        head.append(element('span', 'ref-badge', STATUS_LABELS[result.status]));
        item.append(head);

        item.append(element('p', 'ref-entry', result.reference.raw));

        const match = result.match;
        if (match && result.status !== 'notfound') {
            const meta = element('div', 'ref-meta');
            meta.append(element('strong', '', match.title));
            const details = [
                match.authors.slice(0, 4).join(', ') + (match.authors.length > 4 ? ', dkk.' : ''),
                match.year,
                match.venue
            ].filter(Boolean).join(' · ');
            if (details) {
                meta.append(element('span', '', details));
            }
            const sourceLine = element('span', 'ref-source', `Sumber data: ${match.source}`);
            if (match.doi && /^10\.\d{4,9}\/\S+$/.test(match.doi)) {
                const link = element('a', '', `doi.org/${match.doi}`);
                link.href = `https://doi.org/${encodeURI(match.doi)}`;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                sourceLine.append(document.createTextNode(' · '), link);
            }
            meta.append(sourceLine);
            item.append(meta);

            if (result.comparison) {
                const { percent, matched, total, fragments } = result.comparison;
                const comparison = element('div', 'ref-comparison');
                comparison.append(element(
                    'p',
                    '',
                    `Abstrak resmi muncul di naskah: ${percent}% (${matched} dari ${total} rangkaian empat unit teks).`
                ));
                const track = element('div', 'score-track');
                const bar = element('span');
                bar.style.width = `${percent}%`;
                track.append(bar);
                comparison.append(track);
                if (fragments.length) {
                    comparison.append(element('p', 'ref-fragments-title', 'Frasa yang sama:'));
                    for (const fragment of fragments.slice(0, 3)) {
                        comparison.append(element('mark', 'match-mark', fragment));
                    }
                }
                item.append(comparison);
            } else if (match.abstract === '' || getWords(match.abstract).length < MIN_ABSTRACT_WORDS) {
                item.append(element('p', 'ref-note', 'Sumber resmi tidak menyediakan abstrak, sehingga isi tidak dapat dibandingkan.'));
            }
        } else if (result.status === 'notfound') {
            item.append(element('p', 'ref-note', 'Tidak ada entri yang cukup mirip di Crossref maupun OpenAlex. Bisa jadi sumber belum terindeks (mis. buku, prosiding lokal), atau penulisan kutipan perlu diperiksa.'));
        } else if (result.status === 'error') {
            item.append(element('p', 'ref-note', 'Koneksi ke sumber resmi gagal. Periksa internet Anda lalu coba lagi.'));
        }
        return item;
    }

    function renderSummary(verification) {
        const { results, coverage, bodyMissing } = verification;
        const count = (status) => results.filter((result) => result.status === status).length;
        const withAbstract = results.filter((result) => result.comparison).length;

        summaryBox.replaceChildren();
        const grid = element('div', 'ref-stats');
        for (const [label, value] of [
            ['Referensi diperiksa', results.length],
            ['Terverifikasi', count('verified')],
            ['Perlu diperiksa manual', count('possible')],
            ['Tidak ditemukan', count('notfound') + count('error')]
        ]) {
            const stat = element('div', 'ref-stat');
            stat.append(element('strong', '', String(value)), element('span', '', label));
            grid.append(stat);
        }
        summaryBox.append(grid);

        const lines = [];
        if (coverage) {
            lines.push(`${coverage.percent}% rangkaian empat unit teks pada naskah (di luar daftar pustaka) juga ada di abstrak resmi dari ${withAbstract} referensi.`);
        } else if (withAbstract === 0) {
            lines.push('Belum ada abstrak resmi yang dapat dibandingkan dengan naskah.');
        } else {
            lines.push('Isi naskah belum diisi pada kolom “Naskah Anda”, jadi abstrak belum dapat dibandingkan.');
        }
        if (bodyMissing) {
            lines.push('Judul “Daftar Pustaka” tidak ditemukan pada naskah; seluruh teks naskah dibandingkan.');
        }
        summaryBox.append(element('p', 'ref-summary-text', lines.join(' ')));
        summaryBox.hidden = false;
    }

    /* ---------- Aksi tombol ---------- */

    function extractFromManuscript() {
        const manuscript = getDocumentText();
        if (!manuscript.trim()) {
            setStatus('Isi kolom “Naskah Anda” dulu (tempel atau unggah jurnal), lalu ambil daftar pustakanya.', true);
            return;
        }
        const { references } = splitManuscript(manuscript);
        if (!references) {
            setStatus('Judul “Daftar Pustaka” / “Referensi” tidak ditemukan pada naskah. Tempelkan daftar pustaka secara manual.', true);
            return;
        }
        listInput.value = references;
        setStatus(`Daftar pustaka diambil dari naskah (${splitReferences(references).length} entri terdeteksi). Periksa lagi sebelum verifikasi.`);
    }

    async function runWithConcurrency(items, worker, onProgress) {
        const results = new Array(items.length);
        let next = 0;
        let done = 0;
        async function lane() {
            while (next < items.length) {
                const current = next;
                next += 1;
                results[current] = await worker(items[current]);
                done += 1;
                onProgress(done, items.length);
            }
        }
        await Promise.all(Array.from({ length: Math.min(CONCURRENCY, items.length) }, lane));
        return results;
    }

    async function verifyAll() {
        const entries = splitReferences(listInput.value);
        if (entries.length === 0) {
            setStatus('Daftar pustaka masih kosong. Tempelkan atau ambil dari naskah terlebih dahulu.', true);
            return;
        }
        const limited = entries.slice(0, MAX_REFERENCES);
        const references = limited.map(parseReference);

        verifyButton.disabled = true;
        extractButton.disabled = true;
        resultList.replaceChildren();
        summaryBox.hidden = true;
        setStatus(`Memeriksa 0 dari ${references.length} referensi…`);

        try {
            const results = await runWithConcurrency(
                references,
                verifyReference,
                (done, total) => setStatus(`Memeriksa ${done} dari ${total} referensi…`)
            );

            const manuscript = getDocumentText();
            const { body, references: foundList } = splitManuscript(manuscript);
            const bodyShingleList = getShingles(getWords(body));
            const bodyShingles = new Set(bodyShingleList);
            for (const result of results) {
                compareWithManuscript(result, bodyShingles);
            }

            lastVerification = {
                createdAt: new Date(),
                results,
                coverage: manuscriptCoverage(results, bodyShingleList),
                bodyMissing: manuscript.trim().length > 0 && !foundList
            };

            results.forEach((result, index) => resultList.append(renderResult(result, index)));
            renderSummary(lastVerification);

            const truncated = entries.length > MAX_REFERENCES
                ? ` Hanya ${MAX_REFERENCES} entri pertama yang diperiksa.` : '';
            setStatus(`Selesai memeriksa ${results.length} referensi.${truncated}`);
        } catch (error) {
            setStatus('Terjadi kesalahan saat memeriksa referensi. Coba lagi.', true);
        } finally {
            verifyButton.disabled = false;
            extractButton.disabled = false;
        }
    }

    /* ---------- Ringkasan untuk unduhan Word/PDF ---------- */

    window.getReferenceVerificationSummary = () => {
        if (!lastVerification) {
            return null;
        }
        const { results, coverage } = lastVerification;
        const count = (status) => results.filter((result) => result.status === status).length;
        const lines = [
            `Referensi diperiksa: ${results.length}; terverifikasi: ${count('verified')}; perlu diperiksa manual: ${count('possible')}; tidak ditemukan: ${count('notfound') + count('error')}.`,
            coverage
                ? `Kemiripan naskah dengan abstrak resmi referensi: ${coverage.percent}% (${coverage.matched} dari ${coverage.total} rangkaian empat unit teks).`
                : 'Perbandingan naskah dengan abstrak resmi tidak tersedia.',
            'Sumber data: Crossref dan OpenAlex.'
        ];
        results.forEach((result, index) => {
            const label = STATUS_LABELS[result.status];
            const found = result.match ? ` -> ${result.match.title}${result.match.year ? ` (${result.match.year})` : ''}` : '';
            const similarity = result.comparison ? ` | abstrak muncul di naskah ${result.comparison.percent}%` : '';
            lines.push(`${index + 1}. [${label}] ${result.reference.raw.slice(0, 160)}${found}${similarity}`);
        });
        return { heading: 'Verifikasi referensi resmi', lines };
    };

    extractButton.addEventListener('click', extractFromManuscript);
    verifyButton.addEventListener('click', verifyAll);

})();
