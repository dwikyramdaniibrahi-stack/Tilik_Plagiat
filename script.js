const documentText = document.querySelector('#documentText');
const fileInput = document.querySelector('#fileInput');
const formMessage = document.querySelector('#formMessage');
const globalSearchPanel = document.querySelector('#globalSearchPanel');
const globalSearchStatus = document.querySelector('#globalSearchStatus');
const globalSearchWarnings = document.querySelector('#globalSearchWarnings');
const globalSearchNotice = document.querySelector('#globalSearchNotice');
const searchProgress = document.querySelector('#searchProgress');
const searchProgressBar = document.querySelector('#searchProgressBar');
const searchProgressText = document.querySelector('#searchProgressText');
const globalSearchResults = document.querySelector('#globalSearchResults');
const globalSimilarityValue = document.querySelector('#globalSimilarityValue');
const globalSimilarityStatus = document.querySelector('#globalSimilarityStatus');
const globalSimilarityProgress = document.querySelector('#globalSimilarityProgress');
const globalSimilarityBar = document.querySelector('#globalSimilarityBar');
const globalSimilarityCaption = document.querySelector('#globalSimilarityCaption');
const globalMatchCount = document.querySelector('#globalMatchCount');
const globalMatchedText = document.querySelector('#globalMatchedText');
const similarPapersStatus = document.querySelector('#similarPapersStatus');
const similarPaperResults = document.querySelector('#similarPaperResults');
const uploadStatus = document.querySelector('#uploadStatus');
const filePreview = document.querySelector('#filePreview');
const filePreviewImage = document.querySelector('#filePreviewImage');
const filePreviewName = document.querySelector('#filePreviewName');
const filePreviewSize = document.querySelector('#filePreviewSize');
const libraryPromises = new Map();
let imagePreviewUrl = null;
let uploadedDocument = null;
let lastGlobalSearch = null;
let globalSearchController = null;

const MAX_UPLOAD_SIZE = 10 * 1024 * 1024;
const MAX_EXTRACTED_CHARACTERS = 1_000_000;
const PDF_JS_URL = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
const PDF_JS_WORKER_URL = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
const MAMMOTH_URL = 'https://cdn.jsdelivr.net/npm/mammoth@1.9.0/mammoth.browser.min.js';
const TESSERACT_URL = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
const DOCX_URL = 'https://cdn.jsdelivr.net/npm/docx@8.5.0/build/index.umd.js';
const JSPDF_URL = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';

function getWords(text) {
    return getWordTokenMatches(text).map((match) => match[0].toLocaleLowerCase('id'));
}

function getWordTokenMatches(text) {
    return [...text.matchAll(/[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}\p{Script=Lao}\p{Script=Khmer}\p{Script=Myanmar}]\p{M}*|[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/gu)];
}

const MATCH_PHRASE_SIZE = 4;
const SEARCH_TIME_BUDGET_MS = 120_000;

function getShingles(words, size = MATCH_PHRASE_SIZE) {
    const shingles = [];
    for (let index = 0; index <= words.length - size; index += 1) {
        shingles.push(words.slice(index, index + size).join(' '));
    }
    return shingles;
}

function countWords(text) {
    return `${getWords(text).length} unit teks`;
}

function formatSimilarity(value) {
    return Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });
}

function updateWordCounts() {
    document.querySelector('#documentCount').textContent = countWords(getDocumentText());
}

function getDocumentText() {
    return uploadedDocument ? uploadedDocument.text : documentText.value;
}

function setUploadStatus(message, isError = false, isWarning = false) {
    uploadStatus.textContent = message;
    uploadStatus.classList.toggle('error', isError);
    uploadStatus.classList.toggle('warning', isWarning);
}

function clearFilePreview() {
    if (imagePreviewUrl) {
        URL.revokeObjectURL(imagePreviewUrl);
        imagePreviewUrl = null;
    }

    filePreviewImage.removeAttribute('src');
    filePreviewImage.hidden = true;
    filePreviewName.textContent = '';
    filePreviewSize.textContent = '';
    filePreview.hidden = true;
}

function formatFileSize(bytes) {
    return bytes < 1024 * 1024
        ? `${Math.max(1, Math.round(bytes / 1024))} KB`
        : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function showFilePreview(file) {
    clearFilePreview();
    filePreviewName.textContent = file.name;
    filePreviewSize.textContent = `${formatFileSize(file.size)} · Lampiran tersimpan di sesi browser`;
    if (['jpg', 'jpeg', 'png', 'webp'].includes(file.name.split('.').pop()?.toLowerCase())) {
        const url = URL.createObjectURL(file);
        imagePreviewUrl = url;
        filePreviewImage.src = url;
        filePreviewImage.alt = `Pratinjau ${file.name}`;
        filePreviewImage.hidden = false;
    }
    filePreview.hidden = false;
}

function clearDocumentFilePreview() {
    clearFilePreview();
}

function disableUploadControls(disabled) {
    for (const control of [
        fileInput,
        document.querySelector('#clearButton'),
        document.querySelector('#analyzeButton'),
        document.querySelector('#removeFileButton')
    ]) {
        control.disabled = disabled;
    }
}

function removeUploadedFile() {
    uploadedDocument = null;
    fileInput.value = '';
    clearDocumentFilePreview();
    clearGlobalSearch();
    setUploadStatus('Lampiran dihapus. Kolom naskah manual dapat digunakan.');
    updateWordCounts();
}

async function attachUploadedFile(event) {
    const [file] = event.currentTarget.files;
    if (!file) {
        return;
    }

    const input = fileInput;
    let autoSearchText = null;
    if (file.size === 0) {
        setUploadStatus('File kosong. Pilih file lain.', true);
        input.value = '';
        return;
    }

    if (file.size > MAX_UPLOAD_SIZE) {
        setUploadStatus('Ukuran file maksimal 10 MB.', true);
        input.value = '';
        return;
    }

    clearGlobalSearch();
    disableUploadControls(true);
    setUploadStatus(`Membaca ${file.name}...`);
    try {
        const extension = file.name.split('.').pop()?.toLocaleLowerCase('id') || '';
        const extraction = await extractFileText(file, extension);
        const extractedText = extraction.text.trim();
        if (!extractedText) {
            throw new Error('Tidak ada teks yang dapat dibaca dari file ini.');
        }
        if (extractedText.length > MAX_EXTRACTED_CHARACTERS) {
            throw new Error('Teks hasil ekstraksi terlalu panjang. Batasnya 1 juta karakter.');
        }

        uploadedDocument = { file, text: extractedText };
        showFilePreview(file);
        const warningText = extraction.warnings.length
            ? ` Peringatan ekstraksi: ${extraction.warnings.join(' ')}`
            : '';
        setUploadStatus(
            `File ${file.name} terbaca.${warningText} Pencarian kemiripan daring dimulai otomatis.`,
            false,
            extraction.warnings.length > 0
        );
        autoSearchText = extractedText;

        formMessage.textContent = '';
        updateWordCounts();
    } catch (error) {
        console.error('File extraction failed:', error);
        setUploadStatus(
            error instanceof Error ? error.message : 'File tidak dapat dibaca. Coba pilih file lain.',
            true
        );
    } finally {
        disableUploadControls(false);
        input.value = '';
        if (autoSearchText !== null) {
            void searchOnlineSources(autoSearchText);
        }
    }
}

async function loadExternalLibrary(url, globalName) {
    if (window[globalName]) {
        return window[globalName];
    }

    if (!libraryPromises.has(url)) {
        const promise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = url;
            script.async = true;
            script.onload = () => {
                if (window[globalName]) {
                    resolve(window[globalName]);
                } else {
                    reject(new Error('Komponen pembaca file tidak tersedia.'));
                }
            };
            script.onerror = () => reject(new Error('Komponen pembaca gagal dimuat. Periksa koneksi internet lalu coba lagi.'));
            document.head.append(script);
        });
        libraryPromises.set(url, promise);
    }

    try {
        return await libraryPromises.get(url);
    } catch (error) {
        libraryPromises.delete(url);
        throw error;
    }
}

async function extractPdfText(file) {
    const pdfjs = await loadExternalLibrary(PDF_JS_URL, 'pdfjsLib');
    pdfjs.GlobalWorkerOptions.workerSrc = PDF_JS_WORKER_URL;
    const pdf = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;

    if (pdf.numPages > 40) {
        await pdf.destroy();
        throw new Error('PDF ini memiliki lebih dari 40 halaman dan tidak diproses agar tidak ada halaman yang terlewat. Pecah PDF menjadi file yang lebih kecil.');
    }

    const pages = [];
    const warnings = [];
    const pagesNeedingOcr = [];
    try {
        for (let pageNumber = 1; pageNumber <= pdf.numPages; pageNumber += 1) {
            setUploadStatus(`Membaca halaman PDF ${pageNumber} dari ${pdf.numPages}...`);
            const page = await pdf.getPage(pageNumber);
            const content = await page.getTextContent();
            pages.push(content.items
                .filter((item) => typeof item.str === 'string')
                .map((item) => `${item.str}${item.hasEOL ? '\n' : ' '}`)
                .join('')
                .replace(/[ \t]+\n/g, '\n'));
            if (getWords(pages[pageNumber - 1]).length < 8) {
                pagesNeedingOcr.push(pageNumber);
            }
        }

        if (pagesNeedingOcr.length > 0) {
            let worker = null;
            const unreadablePages = [];
            const lowConfidencePages = [];
            try {
                const tesseract = await loadExternalLibrary(TESSERACT_URL, 'Tesseract');
                worker = await tesseract.createWorker('ind+eng', 1, {
                    logger: (progress) => {
                        if (progress.status === 'recognizing text' && Number.isFinite(progress.progress)) {
                            setUploadStatus(
                                `OCR halaman PDF ${Math.round(progress.progress * 100)}%...`
                            );
                        }
                    }
                });

                for (const pageNumber of pagesNeedingOcr) {
                    let canvas = null;
                    try {
                        setUploadStatus(`Membaca teks hasil scan pada halaman ${pageNumber} dari ${pdf.numPages}...`);
                        const page = await pdf.getPage(pageNumber);
                        const viewport = page.getViewport({ scale: 1.75 });
                        canvas = document.createElement('canvas');
                        canvas.width = Math.ceil(viewport.width);
                        canvas.height = Math.ceil(viewport.height);
                        const context = canvas.getContext('2d', { alpha: false });
                        if (!context) {
                            throw new Error('Canvas untuk OCR tidak tersedia.');
                        }
                        await page.render({ canvasContext: context, viewport }).promise;
                        const result = await worker.recognize(canvas);
                        const ocrText = result.data.text.trim();
                        const originalWordCount = getWords(pages[pageNumber - 1]).length;
                        if (getWords(ocrText).length > originalWordCount) {
                            pages[pageNumber - 1] = ocrText;
                        }
                        if (!ocrText) {
                            unreadablePages.push(pageNumber);
                        }
                        if (Number.isFinite(result.data.confidence) && result.data.confidence < 50) {
                            lowConfidencePages.push(pageNumber);
                        }
                    } catch (error) {
                        console.error(`OCR failed for PDF page ${pageNumber}:`, error);
                        unreadablePages.push(pageNumber);
                    } finally {
                        if (canvas) {
                            canvas.width = 0;
                            canvas.height = 0;
                        }
                    }
                }
            } catch (error) {
                console.error('PDF OCR could not start:', error);
                unreadablePages.push(...pagesNeedingOcr);
            } finally {
                if (worker) {
                    await worker.terminate();
                }
            }

            if (unreadablePages.length > 0) {
                warnings.push(`Teks halaman ${[...new Set(unreadablePages)].join(', ')} tidak dapat dipastikan terbaca; periksa halaman tersebut.`);
            }
            if (lowConfidencePages.length > 0) {
                warnings.push(`Hasil OCR halaman ${lowConfidencePages.join(', ')} kurang jelas dan perlu diperiksa.`);
            }
        }

        const text = pages.join('\n').trim();
        if (!text) {
            throw new Error('Tidak ada teks yang berhasil dibaca dari PDF, termasuk melalui OCR.');
        }
        return { text, warnings };
    } finally {
        await pdf.destroy();
    }
}

async function extractDocxText(file) {
    const mammoth = await loadExternalLibrary(MAMMOTH_URL, 'mammoth');
    const arrayBuffer = await file.arrayBuffer();
    const containsImages = new TextDecoder().decode(arrayBuffer).includes('word/media/');
    const result = await mammoth.extractRawText({ arrayBuffer });
    const text = result.value.trim();
    if (!text) {
        throw new Error('Tidak ada teks yang bisa dibaca di dokumen Word ini.');
    }
    const hasExtractionWarnings = result.messages.some((message) => message.type === 'warning');
    const warnings = [];
    if (hasExtractionWarnings) {
        warnings.push('Word melaporkan elemen dokumen yang mungkin tidak ikut diekstrak; periksa tabel dan kotak teks.');
    }
    if (containsImages) {
        warnings.push('Dokumen Word berisi gambar; tulisan yang tertanam di gambar belum dibaca dengan OCR.');
    }
    return {
        text,
        warnings
    };
}

async function extractHtmlText(file) {
    const extraction = await extractPlainText(file);
    const parsedDocument = new DOMParser().parseFromString(extraction.text, 'text/html');
    parsedDocument.querySelectorAll('script, style, noscript').forEach((element) => element.remove());
    const text = parsedDocument.body.textContent.trim();
    if (!text) {
        throw new Error('Tidak ada teks yang bisa dibaca di file HTML ini.');
    }
    const warnings = [...extraction.warnings];
    if (parsedDocument.querySelector('img')) {
        warnings.push('File HTML berisi gambar; tulisan di dalam gambar tidak ikut diekstrak.');
    }
    return { text, warnings };
}

async function extractRtfText(file) {
    const extraction = await extractPlainText(file);
    const rtf = extraction.text;
    const warnings = [...extraction.warnings];
    const codePage = Number(rtf.match(/\\ansicpg(\d+)/i)?.[1] || 1252);
    let decoder;
    try {
        decoder = new TextDecoder(`windows-${codePage}`);
    } catch {
        decoder = new TextDecoder('windows-1252');
        warnings.push('Encoding RTF tidak dikenali; sebagian karakter khusus mungkin berubah.');
    }

    const text = rtf
        .replace(/(?:\\'[0-9a-f]{2})+/gi, (escapedBytes) => {
            const bytes = [...escapedBytes.matchAll(/\\'([0-9a-f]{2})/gi)]
                .map((match) => Number.parseInt(match[1], 16));
            return decoder.decode(new Uint8Array(bytes));
        })
        .replace(/\\u(-?\d+)\??/g, (_match, value) => {
            const codeUnit = (Number(value) + 65536) % 65536;
            return String.fromCharCode(codeUnit);
        })
        .replace(/\\par[d]? ?|\\line ?/gi, '\n')
        .replace(/\\tab ?/gi, '\t')
        .replace(/\\[a-z]+-?\d* ?/gi, ' ')
        .replace(/[{}]/g, ' ')
        .replace(/[ \t]+/g, ' ')
        .trim();
    if (!text) {
        throw new Error('Tidak ada teks yang bisa dibaca di file RTF ini.');
    }
    return { text, warnings };
}

async function extractPlainText(file) {
    const text = await file.text();
    const replacementCharacters = (text.match(/\uFFFD/g) || []).length;
    if (text.includes('\0') || (text.length > 0 && replacementCharacters / text.length > 0.01)) {
        throw new Error(
            'File berhasil dipilih, tetapi format binernya belum dapat dibaca. Coba simpan sebagai PDF, DOCX, TXT, atau format teks yang didukung.'
        );
    }
    return {
        text,
        warnings: replacementCharacters > 0
            ? ['Sebagian karakter tidak dapat diterjemahkan dari encoding file; periksa teks hasil ekstraksi.']
            : []
    };
}

async function extractImageText(file) {
    const tesseract = await loadExternalLibrary(TESSERACT_URL, 'Tesseract');
    setUploadStatus('Menyiapkan OCR bahasa Indonesia dan Inggris...');
    const worker = await tesseract.createWorker('ind+eng', 1, {
        logger: (progress) => {
            if (progress.status === 'recognizing text' && Number.isFinite(progress.progress)) {
                setUploadStatus(`Membaca tulisan di foto: ${Math.round(progress.progress * 100)}%...`);
            }
        }
    });

    try {
        const result = await worker.recognize(file);
        const text = result.data.text.trim();
        if (!text) {
            throw new Error('Tulisan tidak terbaca. Coba foto yang lebih jelas, terang, dan tidak miring.');
        }
        const warnings = Number.isFinite(result.data.confidence) && result.data.confidence < 50
            ? ['Hasil OCR foto kurang jelas dan perlu diperiksa.']
            : [];
        return { text, warnings };
    } finally {
        await worker.terminate();
    }
}

async function extractFileText(file, extension) {
    if (extension === 'pdf') {
        return extractPdfText(file);
    }
    if (extension === 'docx') {
        return extractDocxText(file);
    }
    if (['jpg', 'jpeg', 'png', 'webp'].includes(extension)) {
        return extractImageText(file);
    }
    if (['html', 'htm'].includes(extension)) {
        return extractHtmlText(file);
    }
    if (extension === 'rtf') {
        return extractRtfText(file);
    }
    return extractPlainText(file);
}

function splitSentences(text) {
    return text.match(/[^.!?]+[.!?]?/g)?.map((sentence) => sentence.trim()).filter(Boolean) || [];
}

function sentenceHasMatch(sentence, referenceShingles) {
    return getShingles(getWords(sentence)).some((shingle) => referenceShingles.has(shingle));
}

function renderMatchedText(text, referenceShingles, container, countElement, emptyMessage) {
    const sentences = splitSentences(text);
    const matches = sentences.filter((sentence) => sentenceHasMatch(sentence, referenceShingles));

    container.replaceChildren();
    countElement.textContent = `${matches.length} ${matches.length === 1 ? 'kalimat' : 'kalimat'} ditandai`;

    if (matches.length === 0) {
        const message = document.createElement('p');
        message.className = 'no-matches';
        message.textContent = emptyMessage;
        container.append(message);
        return;
    }

    const visibleSentences = matches.slice(0, 100);
    for (const sentence of visibleSentences) {
        const paragraph = document.createElement('p');
        const tokenSpans = getWordTokenMatches(sentence);
        const sentenceWords = tokenSpans.map((match) => match[0].toLocaleLowerCase('id'));
        const matchingWordIndexes = new Set();
        for (let index = 0; index <= sentenceWords.length - MATCH_PHRASE_SIZE; index += 1) {
            if (referenceShingles.has(sentenceWords.slice(index, index + MATCH_PHRASE_SIZE).join(' '))) {
                for (let wordIndex = index; wordIndex < index + MATCH_PHRASE_SIZE; wordIndex += 1) {
                    matchingWordIndexes.add(wordIndex);
                }
            }
        }
        paragraph.className = 'matched-sentence';

        let wordIndex = 0;
        let characterOffset = 0;
        while (wordIndex < tokenSpans.length) {
            if (!matchingWordIndexes.has(wordIndex)) {
                wordIndex += 1;
                continue;
            }
            const firstWord = wordIndex;
            while (matchingWordIndexes.has(wordIndex + 1)) {
                wordIndex += 1;
            }
            const start = tokenSpans[firstWord].index;
            const end = tokenSpans[wordIndex].index + tokenSpans[wordIndex][0].length;
            paragraph.append(document.createTextNode(sentence.slice(characterOffset, start)));
            const mark = document.createElement('mark');
            mark.className = 'match-mark';
            mark.textContent = sentence.slice(start, end);
            paragraph.append(mark);
            characterOffset = end;
            wordIndex += 1;
        }
        paragraph.append(document.createTextNode(sentence.slice(characterOffset)));

        container.append(paragraph);
    }

    if (matches.length > visibleSentences.length) {
        const note = document.createElement('p');
        note.className = 'no-matches';
        note.textContent = `Menampilkan ${visibleSentences.length} dari ${matches.length} kalimat yang cocok.`;
        container.append(note);
    }
}

function appendHighlightedSourceText(container, text, phrases) {
    const phraseSet = new Set(phrases);
    const tokenMatches = getWordTokenMatches(text);
    const matchedTokenIndexes = new Set();

    for (let index = 0; index <= tokenMatches.length - MATCH_PHRASE_SIZE; index += 1) {
        const phrase = tokenMatches
            .slice(index, index + MATCH_PHRASE_SIZE)
            .map((match) => match[0].toLocaleLowerCase('id'))
            .join(' ');
        if (phraseSet.has(phrase)) {
            for (let tokenIndex = index; tokenIndex < index + MATCH_PHRASE_SIZE; tokenIndex += 1) {
                matchedTokenIndexes.add(tokenIndex);
            }
        }
    }

    if (matchedTokenIndexes.size === 0) {
        container.textContent = text;
        return;
    }

    const fragment = document.createDocumentFragment();
    let cursor = 0;
    let tokenIndex = 0;
    while (tokenIndex < tokenMatches.length) {
        if (!matchedTokenIndexes.has(tokenIndex)) {
            tokenIndex += 1;
            continue;
        }

        const firstToken = tokenIndex;
        while (matchedTokenIndexes.has(tokenIndex + 1)) {
            tokenIndex += 1;
        }
        const start = tokenMatches[firstToken].index;
        const lastToken = tokenMatches[tokenIndex];
        const end = lastToken.index + lastToken[0].length;
        fragment.append(document.createTextNode(text.slice(cursor, start)));
        const mark = document.createElement('mark');
        mark.className = 'match-mark';
        mark.textContent = text.slice(start, end);
        fragment.append(mark);
        cursor = end;
        tokenIndex += 1;
    }
    fragment.append(document.createTextNode(text.slice(cursor)));
    container.replaceChildren(fragment);
}

function sourceCoverageLabel(source) {
    if (source.comparison_scope === 'open_access_full_text') {
        return `${formatSimilarity(source.match_score)}% cakupan teks penuh OA`;
    }
    if (source.comparison_scope === 'wikipedia_article') {
        return `${formatSimilarity(source.match_score)}% cakupan teks artikel Wikipedia`;
    }
    return getWords(source.description).length >= 20
        ? `${formatSimilarity(source.match_score)}% cakupan pada abstrak/cuplikannya`
        : 'teks sumber terlalu pendek untuk dihitung';
}

function hasArticleTextComparison(source) {
    return source.comparison_scope === 'open_access_full_text'
        || source.comparison_scope === 'wikipedia_article';
}

function renderGlobalSearchResult(source, index) {
    const item = document.createElement('li');
    item.className = 'ref-item global-source-item';
    const matchedPhrases = Array.isArray(source.matched_phrases)
        ? source.matched_phrases.filter((phrase) => typeof phrase === 'string')
        : [];
    const head = document.createElement('div');
    head.className = 'ref-item-head';

    const number = document.createElement('span');
    number.className = 'ref-number';
    number.textContent = String(index + 1).padStart(2, '0');
    head.append(number);

    const provider = document.createElement('span');
    provider.className = 'ref-badge';
    provider.textContent = `${source.provider} · ${sourceCoverageLabel(source)}`;
    head.append(provider);
    item.append(head);

    const title = document.createElement('a');
    title.className = 'global-source-title';
    appendHighlightedSourceText(title, source.title, matchedPhrases);
    try {
        const url = new URL(source.url);
        if (url.protocol !== 'https:' && url.protocol !== 'http:') {
            throw new Error('Unsupported source URL protocol');
        }
        title.href = url.href;
        title.target = '_blank';
        title.rel = 'noopener noreferrer';
    } catch {
        title.removeAttribute('href');
    }
    item.append(title);

    const matchedSections = Array.isArray(source.sections) && source.sections.length > 0
        ? [`Dicari dari bagian naskah ${source.sections.join(', ')}`]
        : [];
    const metadata = [source.kind, source.author, source.year, ...matchedSections].filter(Boolean).join(' · ');
    if (metadata) {
        const meta = document.createElement('p');
        meta.className = 'ref-entry';
        meta.textContent = metadata;
        item.append(meta);
    }
    if (source.description) {
        const description = document.createElement('p');
        description.className = 'ref-summary-text';
        appendHighlightedSourceText(description, source.description, matchedPhrases);
        item.append(description);
    }
    if (matchedPhrases.length > 0) {
        const phrases = document.createElement('p');
        phrases.className = 'ref-summary-text global-match-phrases';
        const sourceTextLabel = source.comparison_scope === 'wikipedia_article'
            ? 'artikel Wikipedia'
            : source.comparison_scope === 'open_access_full_text'
                ? 'teks penuh open-access'
                : 'kutipan sumber';
        phrases.textContent = `Frasa cocok yang ditemukan dalam ${sourceTextLabel}: ${matchedPhrases.join(' · ')}`;
        item.append(phrases);
    }
    return item;
}

function calculateExcerptMatch(source) {
    const excerptWords = getWords(source.description || '');
    if (excerptWords.length < 20) {
        return null;
    }

    const matchedPhrases = new Set(source.matched_source_phrases);
    const matchedWords = new Uint8Array(excerptWords.length);
    let matchedWordCount = 0;
    for (let index = 0; index <= excerptWords.length - MATCH_PHRASE_SIZE; index += 1) {
        if (!matchedPhrases.has(excerptWords.slice(index, index + MATCH_PHRASE_SIZE).join(' '))) {
            continue;
        }
        for (let wordIndex = index; wordIndex < index + MATCH_PHRASE_SIZE; wordIndex += 1) {
            if (matchedWords[wordIndex] === 0) {
                matchedWords[wordIndex] = 1;
                matchedWordCount += 1;
            }
        }
    }
    return Math.round((matchedWordCount / excerptWords.length) * 1000) / 10;
}

function renderSimilarPapers(sources) {
    const scholarlyProviders = new Set(['OpenAlex', 'Crossref', 'Semantic Scholar', 'Europe PMC']);
    const matches = sources
        .filter((source) => scholarlyProviders.has(source.provider) && source.match_score > 0)
        .sort((left, right) => right.match_score - left.match_score);
    const visibleMatches = matches.slice(0, 20);

    similarPaperResults.replaceChildren();
    visibleMatches.forEach((source, index) => {
        source.excerpt_match_score = calculateExcerptMatch(source);
        const item = renderGlobalSearchResult(source, index);
        if (source.excerpt_match_score !== null) {
            const excerptScore = document.createElement('p');
            excerptScore.className = 'ref-note';
            excerptScore.textContent =
                `Kecocokan abstrak/cuplikannya dengan isi naskah: ${formatSimilarity(source.excerpt_match_score)}%.`;
            item.append(excerptScore);
        }
        similarPaperResults.append(item);
    });

    if (matches.length === 0) {
        similarPapersStatus.textContent =
            'Pencarian selesai, tetapi belum ditemukan kecocokan empat unit teks berurutan pada metadata, abstrak, atau cuplikan makalah yang terindeks.';
        return [];
    }

    similarPapersStatus.textContent = matches.length > visibleMatches.length
        ? `${matches.length} karya ilmiah dengan kecocokan frasa ditemukan. Menampilkan ${visibleMatches.length} dengan perkiraan cakupan tertinggi; judulnya tidak harus sama dengan naskah.`
        : `${matches.length} karya ilmiah dengan kecocokan frasa ditemukan; judulnya tidak harus sama dengan naskah.`;
    return visibleMatches;
}

function getOnlineAnalysisText(text) {
    const headingPattern = /^\s*(?:daftar\s+(?:pustaka|referensi|rujukan)|referensi|rujukan|references|bibliography)\s*:?\s*$/gimu;
    const headings = [...text.matchAll(headingPattern)];
    const body = headings.length > 0 ? text.slice(0, headings[headings.length - 1].index) : text;
    return body.replace(/“[^”]*”|„[^“]*“|«[^»]*»|"[^"]*"|^\s*>[^\r\n]*$/gimu, ' ');
}

function mergeSearchSource(sourceMap, source) {
    const key = source.url.toLocaleLowerCase('id');
    let existing = sourceMap.get(key);
    if (!existing) {
        existing = {
            ...source,
            allMatchedPhrases: new Set(source.all_matched_phrases),
            sections: new Set(source.sections || []),
            bestBatchScore: source.match_score
        };
        delete existing.all_matched_phrases;
        sourceMap.set(key, existing);
        return;
    }

    for (const phrase of source.all_matched_phrases) {
        existing.allMatchedPhrases.add(phrase);
    }
    for (const section of source.sections || []) {
        existing.sections.add(section);
    }
    const incomingFullText = hasArticleTextComparison(source);
    const existingFullText = hasArticleTextComparison(existing);
    if (incomingFullText && !existingFullText) {
        existing.allMatchedPhrases = new Set(source.all_matched_phrases);
    } else if (!existingFullText || incomingFullText) {
        for (const phrase of source.all_matched_phrases) {
            existing.allMatchedPhrases.add(phrase);
        }
    }
    if ((incomingFullText && !existingFullText)
        || (incomingFullText === existingFullText && source.match_score > existing.bestBatchScore)) {
        existing.provider = source.provider;
        existing.title = source.title;
        existing.url = source.url;
        existing.description = source.description;
        existing.author = source.author;
        existing.year = source.year;
        existing.kind = source.kind;
        existing.matched_phrases = source.matched_phrases;
        existing.comparison_scope = source.comparison_scope || 'excerpt';
        existing.bestBatchScore = source.match_score;
    }
}

function calculateCoverageScores(words, overallPhrases, sourcePhraseSets) {
    const sourceIndexesByPhrase = new Map();
    sourcePhraseSets.forEach((phrases, sourceIndex) => {
        for (const phrase of phrases) {
            let sourceIndexes = sourceIndexesByPhrase.get(phrase);
            if (!sourceIndexes) {
                sourceIndexes = [];
                sourceIndexesByPhrase.set(phrase, sourceIndexes);
            }
            sourceIndexes.push(sourceIndex);
        }
    });

    const sourceCoveredCounts = new Uint32Array(sourcePhraseSets.length);
    const sourceCoveredEnds = new Uint32Array(sourcePhraseSets.length);
    let overallCoveredWords = 0;
    let overallCoveredEnd = 0;
    for (let index = 0; index <= words.length - MATCH_PHRASE_SIZE; index += 1) {
        const phrase = words.slice(index, index + MATCH_PHRASE_SIZE).join(' ');
        const matchEnd = index + MATCH_PHRASE_SIZE;
        if (overallPhrases.has(phrase)) {
            if (index >= overallCoveredEnd) {
                overallCoveredWords += MATCH_PHRASE_SIZE;
            } else if (matchEnd > overallCoveredEnd) {
                overallCoveredWords += matchEnd - overallCoveredEnd;
            }
            overallCoveredEnd = Math.max(overallCoveredEnd, matchEnd);
        }
        for (const sourceIndex of sourceIndexesByPhrase.get(phrase) || []) {
            const coveredEnd = sourceCoveredEnds[sourceIndex];
            if (index >= coveredEnd) {
                sourceCoveredCounts[sourceIndex] += MATCH_PHRASE_SIZE;
            } else if (matchEnd > coveredEnd) {
                sourceCoveredCounts[sourceIndex] += matchEnd - coveredEnd;
            }
            sourceCoveredEnds[sourceIndex] = Math.max(coveredEnd, matchEnd);
        }
    }

    const toPercent = (count) => words.length > 0
        ? Math.round((count / words.length) * 1000) / 10
        : 0;
    return {
        overall_similarity: toPercent(overallCoveredWords),
        source_scores: [...sourceCoveredCounts].map(toPercent)
    };
}

async function searchOnlineSources(text) {
    if (globalSearchController) {
        globalSearchController.abort();
    }
    const controller = new AbortController();
    globalSearchController = controller;
    globalSearchPanel.hidden = false;
    globalSearchResults.replaceChildren();
    similarPaperResults.replaceChildren();
    similarPapersStatus.textContent =
        'Mencari karya ilmiah dari berbagai bagian naskah; pencarian dibatasi sekitar dua menit. Judul makalah tidak harus sama.';
    globalSearchWarnings.textContent = '';
    globalSearchNotice.textContent = '';
    globalSearchStatus.classList.remove('error');
    globalSearchStatus.textContent = 'Menyiapkan pencarian dari isi utama naskah…';
    searchProgress.hidden = false;
    searchProgressBar.value = 0;
    searchProgressText.textContent = 'Menyiapkan bagian pencarian…';
    globalSearchPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    setSummaryDownloadsDisabled(true);
    globalSimilarityValue.textContent = '—';
    globalSimilarityStatus.textContent = 'Sedang mencari';
    globalSimilarityProgress.setAttribute('aria-valuenow', '0');
    globalSimilarityBar.style.width = '0%';
    globalSimilarityCaption.textContent = '';
    globalMatchedText.replaceChildren();
    globalMatchCount.textContent = 'Menunggu hasil';
    lastGlobalSearch = null;

    const sourceMap = new Map();
    const matchedPhrases = new Set();
    const queries = [];
    const warnings = new Set();
    let queryCount = null;
    let totalChunks = null;
    let processedChunks = 0;
    let excludedWords = null;
    let providers = [];
    let notice = '';
    let queryOffset = 0;
    const searchDeadline = Date.now() + SEARCH_TIME_BUDGET_MS;
    let reachedTimeLimit = false;

    try {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) {
            throw new Error('Token keamanan tidak tersedia. Muat ulang halaman lalu coba lagi.');
        }
        const analysisText = getOnlineAnalysisText(text);
        const documentWords = getWords(analysisText);

        while (queryCount === null || queryOffset < queryCount) {
            const remainingMs = searchDeadline - Date.now();
            if (remainingMs <= 0) {
                reachedTimeLimit = true;
                break;
            }
            const requestController = new AbortController();
            const abortRequest = () => requestController.abort();
            const budgetTimeout = setTimeout(abortRequest, remainingMs);
            controller.signal.addEventListener('abort', abortRequest, { once: true });
            let response;
            let data;
            try {
                response = await fetch('global-search.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': token
                    },
                    body: JSON.stringify({ text, query_offset: queryOffset }),
                    signal: requestController.signal
                });
                data = await response.json().catch((error) => {
                    if (requestController.signal.aborted) throw error;
                    return null;
                });
            } catch (error) {
                if (controller.signal.aborted) {
                    throw error;
                }
                if (requestController.signal.aborted) {
                    reachedTimeLimit = true;
                    break;
                }
                throw error;
            } finally {
                clearTimeout(budgetTimeout);
                controller.signal.removeEventListener('abort', abortRequest);
            }
            if (!response.ok) {
                throw new Error(data?.error || `Pencarian gagal (HTTP ${response.status}).`);
            }
            if (!data) {
                if (response.redirected) {
                    throw new Error('Sesi login mungkin telah berakhir. Masuk kembali, lalu ulangi pencarian.');
                }
                const contentType = response.headers.get('content-type') || '';
                throw new Error(contentType.toLowerCase().includes('application/json')
                    ? 'Server mengirim JSON yang tidak valid untuk batch pencarian.'
                    : `Server tidak mengirim JSON (HTTP ${response.status}, ${contentType || 'content type tidak diketahui'}).`);
            }
            if (!Array.isArray(data.sources) || !Array.isArray(data.queries)
                || !Array.isArray(data.matched_phrases) || !Array.isArray(data.warnings)
                || !Array.isArray(data.providers)
                || !Number.isInteger(data.query_offset) || data.query_offset !== queryOffset
                || !Number.isInteger(data.processed_queries) || data.processed_queries < 1
                || data.processed_queries !== data.queries.length
                || !Number.isInteger(data.query_count) || data.query_count < 1
                || queryOffset + data.processed_queries > data.query_count
                || !Number.isInteger(data.total_chunks) || data.total_chunks < 1
                || !Number.isInteger(data.searched_chunks) || data.searched_chunks < 1
                || !Number.isInteger(data.excluded_words) || data.excluded_words < 0
                || !Number.isInteger(data.count) || data.count !== data.sources.length
                || !Number.isInteger(data.displayed_count) || data.displayed_count !== data.sources.length
                || !Number.isFinite(data.search_coverage) || data.search_coverage < 0 || data.search_coverage > 100
                || data.sources.some((source) =>
                    typeof source.url !== 'string' || typeof source.title !== 'string'
                    || typeof source.provider !== 'string' || typeof source.description !== 'string'
                    || !Number.isFinite(source.match_score) || source.match_score < 0 || source.match_score > 100
                    || !Array.isArray(source.matched_phrases) || !Array.isArray(source.all_matched_phrases)
                    || source.all_matched_phrases.some((phrase) => typeof phrase !== 'string'))
                || data.matched_phrases.some((phrase) => typeof phrase !== 'string')) {
                throw new Error('Data batch laporan kemiripan tidak lengkap. Pencarian seluruh naskah dihentikan.');
            }

            if (queryCount === null) {
                queryCount = data.query_count;
                totalChunks = data.total_chunks;
                excludedWords = data.excluded_words;
                providers = data.providers;
                notice = data.notice || '';
            } else if (data.query_count !== queryCount || data.total_chunks !== totalChunks
                || data.excluded_words !== excludedWords) {
                throw new Error('Rencana pencarian berubah di tengah proses. Jalankan kembali pemeriksaan.');
            }

            for (const query of data.queries) {
                queries.push(query);
            }
            for (const phrase of data.matched_phrases) {
                matchedPhrases.add(phrase);
            }
            for (const source of data.sources) {
                mergeSearchSource(sourceMap, source);
            }
            for (const warning of data.warnings) {
                if (typeof warning === 'string') warnings.add(warning);
            }

            queryOffset += data.processed_queries;
            processedChunks += data.searched_chunks;
            if (processedChunks > totalChunks) {
                throw new Error('Jumlah bagian pencarian dari server tidak valid.');
            }
            const progressPercent = Math.min(100, (processedChunks / totalChunks) * 100);
            searchProgressBar.value = progressPercent;
            searchProgressText.textContent =
                `${formatSimilarity(progressPercent)}% · ${processedChunks} dari ${totalChunks} bagian`;
            globalSearchStatus.textContent =
                `Mencari sumber: ${processedChunks}/${totalChunks} bagian, ${queryOffset}/${queryCount} kueri. ${sourceMap.size} sumber ditemukan sejauh ini.`;
        }

        if (queryCount === null) {
            throw new Error('Batas pencarian dua menit tercapai sebelum batch pertama selesai. Coba lagi atau gunakan naskah yang lebih pendek.');
        }
        if (processedChunks !== totalChunks && !reachedTimeLimit) {
            throw new Error(`Pencarian hanya mencakup ${processedChunks} dari ${totalChunks} bagian naskah.`);
        }
        const searchLimited = reachedTimeLimit || queryOffset < queryCount || processedChunks < totalChunks;
        if (reachedTimeLimit) {
            warnings.add('Batas waktu pencarian dua menit tercapai. Hasil dan skor di bawah ini bersifat sementara dan mungkin belum mencakup seluruh naskah.');
        }

        const sourceRecords = [...sourceMap.values()];
        const coverageScores = calculateCoverageScores(
            documentWords,
            matchedPhrases,
            sourceRecords.map((source) => source.allMatchedPhrases)
        );
        const overallSimilarity = coverageScores.overall_similarity;
        const sources = sourceRecords.map((source, index) => {
            const { allMatchedPhrases, bestBatchScore, ...result } = source;
            result.sections = [...source.sections].sort((left, right) => left - right);
            result.matched_source_phrases = [...allMatchedPhrases];
            result.match_score = coverageScores.source_scores[index];
            return result;
        });
        sources.sort((left, right) => right.match_score - left.match_score);
        const hasComparableSourceText = sources.some((source) =>
            hasArticleTextComparison(source)
            || getWords(source.description).length >= 20);
        const paperMatches = renderSimilarPapers(sources);
        const displayedSources = sources.slice(0, 35);
        const searchCoverage = totalChunks > 0
            ? Math.round((processedChunks / totalChunks) * 1000) / 10
            : 0;

        lastGlobalSearch = {
            queries,
            query_count: queryCount,
            total_chunks: totalChunks,
            searched_chunks: processedChunks,
            search_coverage: searchCoverage,
            search_limited: searchLimited,
            count: sources.length,
            displayed_count: displayedSources.length,
            overall_similarity: hasComparableSourceText ? overallSimilarity : null,
            excluded_words: excludedWords,
            matched_phrases: [...matchedPhrases],
            paper_matches: paperMatches,
            sources: displayedSources,
            providers,
            warnings: [...warnings],
            notice
        };
        globalSimilarityValue.textContent = hasComparableSourceText
            ? `${formatSimilarity(overallSimilarity)}%`
            : '—';
        globalSimilarityStatus.textContent = hasComparableSourceText
            ? overallSimilarity > 0
            ? 'Frasa cocok ditemukan pada teks pembanding yang terjaring'
            : '0% pada teks pembanding yang terjaring'
            : sources.length > 0
                ? 'Teks pembanding tidak cukup'
                : 'Tidak ada sumber pembanding';
        globalSimilarityProgress.setAttribute('aria-valuenow', String(overallSimilarity));
        globalSimilarityBar.style.width = `${overallSimilarity}%`;
        const partialScoreNote = searchLimited
            ? `Pencarian hanya mencakup ${processedChunks} dari ${totalChunks} bagian; skor dapat lebih rendah karena sumber pada bagian yang belum dicari tidak ditemukan. `
            : '';
        globalSimilarityCaption.textContent = partialScoreNote + (hasComparableSourceText
            ? `Persentase posisi unit teks pada isi utama yang tercakup oleh kecocokan empat unit berurutan dalam teks pembanding yang tersedia (teks artikel open-access/Wikipedia atau abstrak/cuplikannya). Setiap posisi dihitung sekali. Sekitar ${excludedWords} unit teks dari daftar pustaka dan kutipan yang dikenali dikecualikan.`
            : 'Skor belum dapat dihitung karena tidak ada teks penuh atau abstrak/cuplikannya yang cukup panjang untuk dibandingkan. Ini bukan bukti naskah bebas kemiripan.');
        renderMatchedText(
            analysisText,
            matchedPhrases,
            globalMatchedText,
            globalMatchCount,
            hasComparableSourceText
                ? 'Tidak ditemukan rangkaian empat unit teks yang sama pada abstrak/cuplikan sumber yang ditemukan.'
                : 'Belum ada teks sumber yang cukup untuk dibandingkan dengan naskah.'
        );
        if (displayedSources.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'ref-item';
            empty.textContent = 'Tidak ada hasil yang ditemukan dari sumber yang merespons.';
            globalSearchResults.append(empty);
        } else {
            displayedSources.forEach((source, index) => {
                globalSearchResults.append(renderGlobalSearchResult(source, index));
            });
        }
        const sourceCountMessage = sources.length > displayedSources.length
            ? `${sources.length} sumber ditemukan; ${displayedSources.length} teratas ditampilkan`
            : `${sources.length} sumber ditemukan`;
        globalSearchStatus.textContent = searchLimited
            ? `Pencarian dibatasi: ${sourceCountMessage} dari ${queryOffset}/${queryCount} kueri; tercakup ${processedChunks} dari ${totalChunks} bagian naskah (${formatSimilarity(searchCoverage)}%). Sumber yang diperiksa: ${providers.join(', ')}.`
            : `${sourceCountMessage} dari ${queryCount} kueri yang mencakup semua ${processedChunks} bagian naskah (${formatSimilarity(searchCoverage)}%). Sumber yang diperiksa: ${providers.join(', ')}.`;
        globalSearchWarnings.textContent = [...warnings].join(' ');
        globalSearchNotice.textContent = notice;
        searchProgressBar.value = searchCoverage;
        searchProgressText.textContent = searchLimited
            ? `Batas waktu · ${processedChunks} dari ${totalChunks} bagian`
            : `Selesai · ${processedChunks} dari ${totalChunks} bagian`;
        setSummaryDownloadsDisabled(false);
    } catch (error) {
        if (error.name === 'AbortError') {
            return;
        }
        console.error('Online source search failed:', error);
        const progressMessage = totalChunks !== null
            ? `Pencarian terhenti setelah ${processedChunks} dari ${totalChunks} bagian. Skor final tidak ditampilkan. `
            : '';
        globalSearchStatus.textContent = `${progressMessage}${error.message || 'Pencarian sumber daring gagal. Coba lagi.'}`;
        similarPapersStatus.textContent = error.message || 'Pencarian makalah serupa gagal. Coba lagi.';
        globalSearchStatus.classList.add('error');
        globalSimilarityValue.textContent = '—';
        globalSimilarityStatus.textContent = 'Pemeriksaan tidak lengkap';
        globalSimilarityCaption.textContent = 'Laporan kemiripan tidak berhasil dibuat.';
        globalMatchCount.textContent = 'Laporan tidak tersedia';
        searchProgressText.textContent = totalChunks !== null
            ? `Terhenti · ${processedChunks} dari ${totalChunks} bagian`
            : 'Pemeriksaan tidak berhasil dimulai.';
    } finally {
        if (globalSearchController === controller) {
            globalSearchController = null;
        }
    }
}

function clearGlobalSearch() {
    if (globalSearchController) {
        globalSearchController.abort();
        globalSearchController = null;
    }
    globalSearchPanel.hidden = true;
    globalSearchStatus.textContent = '';
    globalSearchStatus.classList.remove('error');
    globalSearchWarnings.textContent = '';
    globalSearchNotice.textContent = '';
    searchProgress.hidden = true;
    searchProgressBar.value = 0;
    searchProgressText.textContent = '';
    globalSearchResults.replaceChildren();
    setSummaryDownloadsDisabled(true);
    globalSimilarityValue.textContent = '0%';
    globalSimilarityStatus.textContent = 'Menunggu pencarian';
    globalSimilarityProgress.setAttribute('aria-valuenow', '0');
    globalSimilarityBar.style.width = '0%';
    globalSimilarityCaption.textContent = '';
    globalMatchCount.textContent = '0 kalimat ditandai';
    globalMatchedText.replaceChildren();
    lastGlobalSearch = null;
    similarPaperResults.replaceChildren();
    similarPapersStatus.textContent = '';
}

function setSummaryDownloadsDisabled(disabled) {
    for (const button of [
        document.querySelector('#downloadWordButton'),
        document.querySelector('#downloadPdfButton')
    ]) {
        button.disabled = disabled;
    }
}

function clearTexts() {
    documentText.value = '';
    uploadedDocument = null;
    fileInput.value = '';
    disableUploadControls(false);
    setUploadStatus('');
    clearDocumentFilePreview();
    clearGlobalSearch();
    formMessage.textContent = '';
    updateWordCounts();
    documentText.focus();
}

function loadTextFile(event) {
    return attachUploadedFile(event);
}

function getSummarySections() {
    const markedSentences = [...document.querySelectorAll('.matched-sentence')]
        .map((paragraph) => paragraph.textContent);
    const createdAt = new Date().toLocaleString('id-ID');

    const referenceSection = typeof window.getReferenceVerificationSummary === 'function'
        ? window.getReferenceVerificationSummary()
        : null;
    const onlineSearchSection = lastGlobalSearch
        ? {
            heading: 'Pencarian sumber daring',
            lines: [
                `Kueri penelusuran: ${lastGlobalSearch.queries.map((item) => item.query).join(' | ')}`,
                `Bagian naskah yang dijadikan kueri: ${lastGlobalSearch.searched_chunks} dari ${lastGlobalSearch.total_chunks} (${formatSimilarity(lastGlobalSearch.search_coverage)}%).`,
                `Perkiraan cakupan kecocokan keseluruhan: ${Number.isFinite(lastGlobalSearch.overall_similarity)
                    ? `${formatSimilarity(lastGlobalSearch.overall_similarity)}% pada teks artikel open-access/Wikipedia atau abstrak/cuplikannya yang terjaring.`
                    : 'Belum dapat dihitung karena tidak ada teks pembanding yang cukup untuk dibandingkan.'}`,
                `Kata dalam daftar pustaka dan kutipan yang dikenali dikecualikan: ${lastGlobalSearch.excluded_words}.`,
                `Jumlah sumber ditemukan: ${lastGlobalSearch.count}; ditampilkan: ${lastGlobalSearch.displayed_count}. Penyedia: ${(lastGlobalSearch.providers || []).join(', ')}.`,
                ...(lastGlobalSearch.warnings || []),
                ...(lastGlobalSearch.sources || []).map((source) =>
                    `[${source.provider}; ${sourceCoverageLabel(source)}; bagian ${(source.sections || []).join(', ')}] ${source.title} — ${source.url}`)
            ]
        }
        : null;
    const similarPapersSection = lastGlobalSearch
        ? {
            heading: 'Makalah dengan isi paling mirip',
            lines: lastGlobalSearch.paper_matches.length > 0
                ? [
                    ...lastGlobalSearch.paper_matches.map((source) =>
                        `[${source.provider}; ${sourceCoverageLabel(source)}${Number.isFinite(source.excerpt_match_score) ? `; ${formatSimilarity(source.excerpt_match_score)}% kecocokan abstrak/cuplikannya` : ''}] ${source.title} — ${source.url}`),
                    'Kecocokan dihitung dari teks artikel Wikipedia atau teks penuh open-access Europe PMC/PMC jika tersedia; sumber lainnya memakai metadata, abstrak, atau cuplikan. Hasil bukan skor resmi Turnitin.'
                ]
                : ['Tidak ditemukan kecocokan empat unit teks berurutan pada kandidat karya ilmiah yang ditemukan.'],
        }
        : null;
    return [
        {
            heading: 'Informasi pemeriksaan',
            lines: [
                `Tanggal: ${createdAt}`,
                `File naskah: ${uploadedDocument ? uploadedDocument.file.name : 'Teks dimasukkan manual'}`
            ]
        },
        ...(onlineSearchSection ? [onlineSearchSection] : []),
        ...(similarPapersSection ? [similarPapersSection] : []),
        {
            heading: 'Bagian naskah yang ditandai',
            lines: markedSentences.length ? markedSentences : ['Tidak ditemukan bagian yang ditandai.']
        },
        ...(referenceSection ? [referenceSection] : []),
        {
            heading: 'Catatan',
            lines: [
                'Pencarian daring memeriksa indeks sumber yang tersedia dan tidak mencakup seluruh internet atau basis data Turnitin.',
                'Skor merupakan indikasi kemiripan pada metadata, abstrak, atau ringkasan yang tersedia, bukan keputusan plagiarisme.'
            ]
        }
    ];
}

function downloadBlob(blob, fileName) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

async function runSummaryDownload(generateFile, errorMessage) {
    const buttons = [
        document.querySelector('#downloadWordButton'),
        document.querySelector('#downloadPdfButton')
    ];
    buttons.forEach((button) => {
        button.disabled = true;
    });
    formMessage.textContent = '';

    try {
        await generateFile();
    } catch (error) {
        console.error('Summary export failed:', error);
        formMessage.textContent = errorMessage;
    } finally {
        buttons.forEach((button) => {
            button.disabled = !lastGlobalSearch || globalSearchController !== null;
        });
    }
}

function downloadWordSummary() {
    return runSummaryDownload(async () => {
        const docx = await loadExternalLibrary(DOCX_URL, 'docx');
        const children = [
            new docx.Paragraph({ text: 'TILIK', heading: docx.HeadingLevel.TITLE }),
            new docx.Paragraph({ text: 'Ringkasan Analisis Naskah', heading: docx.HeadingLevel.HEADING_1 })
        ];

        for (const section of getSummarySections()) {
            children.push(new docx.Paragraph({
                text: section.heading,
                heading: docx.HeadingLevel.HEADING_2,
                spacing: { before: 240, after: 100 }
            }));
            for (const line of section.lines) {
                children.push(new docx.Paragraph({
                    text: line,
                    spacing: { after: 100 }
                }));
            }
        }

        const documentFile = new docx.Document({
            creator: 'Tilik',
            title: 'Ringkasan Analisis Tilik',
            sections: [{ children }]
        });
        const blob = await docx.Packer.toBlob(documentFile);
        downloadBlob(blob, 'ringkasan-tilik.docx');
    }, 'Gagal membuat file Word. Periksa koneksi internet, lalu coba lagi.');
}

function downloadPdfSummary() {
    return runSummaryDownload(async () => {
        const jspdf = await loadExternalLibrary(JSPDF_URL, 'jspdf');
        const pdf = new jspdf.jsPDF({ unit: 'mm', format: 'a4' });
        const margin = 16;
        const pageWidth = pdf.internal.pageSize.getWidth();
        const pageHeight = pdf.internal.pageSize.getHeight();
        const contentWidth = pageWidth - (margin * 2);
        let y = 20;

        function addLines(text, fontSize, bold, after = 3) {
            pdf.setFont('helvetica', bold ? 'bold' : 'normal');
            pdf.setFontSize(fontSize);
            const safeText = text.replace(/[^\x20-\x7E]/g, '?');
            const wrappedLines = pdf.splitTextToSize(safeText, contentWidth);
            const lineHeight = fontSize * 0.42;

            for (const line of wrappedLines) {
                if (y + lineHeight > pageHeight - margin) {
                    pdf.addPage();
                    y = margin;
                }
                pdf.text(line, margin, y);
                y += lineHeight;
            }
            y += after;
        }

        addLines('TILIK - RINGKASAN ANALISIS NASKAH', 18, true, 6);
        for (const section of getSummarySections()) {
            addLines(section.heading, 13, true, 2);
            for (const line of section.lines) {
                addLines(line, 10, false, 1.5);
            }
            y += 3;
        }

        downloadBlob(pdf.output('blob'), 'ringkasan-tilik.pdf');
    }, 'Gagal membuat file PDF. Periksa koneksi internet, lalu coba lagi.');
}

function handleTextInput() {
    if (uploadedDocument) {
        uploadedDocument = null;
        fileInput.value = '';
        clearDocumentFilePreview();
        setUploadStatus('Lampiran dilepas karena kolom naskah diubah manual.');
    }
    updateWordCounts();
    formMessage.textContent = '';
    clearGlobalSearch();
}

function runDocumentSearch() {
    const text = getDocumentText().trim();
    if (text.length < 80) {
        formMessage.textContent = 'Masukkan atau unggah naskah minimal 80 karakter untuk pencarian.';
        documentText.focus({ preventScroll: true });
        return false;
    }
    if (text.length > MAX_EXTRACTED_CHARACTERS) {
        formMessage.textContent = 'Pencarian dibatasi maksimal 1.000.000 karakter.';
        documentText.focus({ preventScroll: true });
        return false;
    }

    formMessage.textContent = '';
    globalSearchStatus.classList.remove('error');
    void searchOnlineSources(text);
    return true;
}

function handleStepAction(event) {
    const card = event.currentTarget;
    for (const stepCard of document.querySelectorAll('.step-card')) {
        if (stepCard === card) {
            stepCard.setAttribute('aria-current', 'step');
        } else {
            stepCard.removeAttribute('aria-current');
        }
    }

    const checker = document.querySelector('#pemeriksa');
    if (card.dataset.stepAction === 'input') {
        checker.scrollIntoView({ behavior: 'smooth', block: 'start' });
        documentText.focus({ preventScroll: true });
        return;
    }

    if (card.dataset.stepAction === 'search') {
        if (!runDocumentSearch()) {
            checker.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        return;
    }

    if (globalSearchPanel.hidden) {
        formMessage.textContent = 'Unggah makalah atau tempel teks, lalu jalankan pencarian.';
        checker.scrollIntoView({ behavior: 'smooth', block: 'start' });
        document.querySelector('#analyzeButton').focus({ preventScroll: true });
        return;
    }

    globalSearchPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    globalSearchPanel.focus({ preventScroll: true });
}

documentText.addEventListener('input', handleTextInput);
for (const stepCard of document.querySelectorAll('.step-card')) {
    stepCard.addEventListener('click', handleStepAction);
}
document.querySelector('#analyzeButton').addEventListener('click', runDocumentSearch);
document.querySelector('#clearButton').addEventListener('click', clearTexts);
document.querySelector('#downloadWordButton').addEventListener('click', downloadWordSummary);
document.querySelector('#downloadPdfButton').addEventListener('click', downloadPdfSummary);
fileInput.addEventListener('change', loadTextFile);
document.querySelector('#removeFileButton').addEventListener('click', removeUploadedFile);

const navigationLinks = document.querySelectorAll('.main-nav a');
function updateCurrentNavigationLink() {
    const currentHash = window.location.hash;
    for (const link of navigationLinks) {
        if (currentHash && link.hash === currentHash) {
            link.setAttribute('aria-current', 'location');
        } else {
            link.removeAttribute('aria-current');
        }
    }
}

window.addEventListener('hashchange', updateCurrentNavigationLink);
updateCurrentNavigationLink();
