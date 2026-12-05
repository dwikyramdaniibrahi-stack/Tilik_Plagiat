const loginForm = document.querySelector('#loginForm');
const registerForm = document.querySelector('#registerForm');
const verifyForm = document.querySelector('#verifyForm');
const resendForm = document.querySelector('#resendForm');
const loginSwitch = document.querySelector('#loginSwitch');
const registerSwitch = document.querySelector('#registerSwitch');
const verifySwitch = document.querySelector('#verifySwitch');
const authMessage = document.querySelector('#authMessage');
const provinceSelect = document.querySelector('#provinceCode');
const regencySelect = document.querySelector('#regencyCode');
const provinceNameInput = document.querySelector('#provinceName');
const regencyNameInput = document.querySelector('#regencyName');
const regionStatus = document.querySelector('#regionStatus');
let regencyRequest;

const statusMessages = {
    'verification-sent': 'Kode OTP telah dikirim. Masukkan kode tersebut untuk memverifikasi email.',
    'verify-required': 'Verifikasi email Anda terlebih dahulu sebelum masuk.',
    verified: 'Email berhasil diverifikasi. Silakan masuk.',
    'already-verified': 'Email ini sudah terverifikasi. Silakan masuk.',
    'verification-invalid': 'Kode OTP tidak benar atau sudah tidak berlaku. Periksa kode atau kirim ulang.',
    'verification-expired': 'Kode OTP sudah kedaluwarsa. Minta kode baru.',
    'verification-attempts': 'Batas percobaan kode tercapai. Minta kode baru.',
    'verification-missing': 'Kode OTP tidak ditemukan. Minta kode baru.',
    'verification-cooldown': 'Tunggu satu menit sebelum meminta kode baru.',
    'verification-rate-limit': 'Batas pengiriman kode harian tercapai. Coba lagi besok.',
    'email-error': 'Email belum dapat dikirim. Periksa konfigurasi SMTP atau coba kirim ulang.',
    'login-invalid': 'Email atau kata sandi tidak cocok.',
    name: 'Nama lengkap harus berisi 2 sampai 100 karakter.',
    email: 'Masukkan alamat email yang valid, maksimal 254 byte.',
    region: 'Pilih provinsi dan kabupaten/kota yang valid sebelum mendaftar.',
    password: 'Kata sandi harus berisi 8 sampai 72 byte.',
    'password-mismatch': 'Konfirmasi kata sandi belum sama. Periksa kembali kedua kolom kata sandi.',
    exists: 'Email tersebut sudah terdaftar. Silakan masuk atau gunakan email lain.',
    database: 'Database belum dapat dihubungkan. Pastikan MySQL aktif dan database Tilik sudah disiapkan.',
    csrf: 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.',
    invalid: 'Periksa kembali data yang dimasukkan.',
    logout: 'Anda telah keluar dari akun.'
};

function setMode(mode) {
    const registering = mode === 'register';
    const verifying = mode === 'verify';
    loginForm.hidden = registering || verifying;
    registerForm.hidden = !registering;
    verifyForm.hidden = !verifying;
    resendForm.hidden = !verifying;
    loginSwitch.hidden = registering;
    registerSwitch.hidden = !registering;
    verifySwitch.hidden = !verifying;
    document.querySelector('#formEyebrow').textContent =
        registering ? 'MULAI DARI SINI' : (verifying ? 'VERIFIKASI EMAIL' : 'SELAMAT DATANG KEMBALI');
    document.querySelector('#formTitle').textContent =
        registering ? 'Buat akun Tilik' : (verifying ? 'Verifikasi email' : 'Masuk ke Tilik');
    document.querySelector('#formDescription').textContent = registering
        ? 'Daftar untuk masuk ke ruang kerja pemeriksa kemiripan.'
        : (verifying
            ? 'Masukkan kode OTP yang dikirim ke alamat email Anda.'
            : 'Masuk untuk melanjutkan pemeriksaan naskah Anda.');
}

function showMessage(message, success = false) {
    authMessage.textContent = message;
    authMessage.classList.toggle('success-message', success);
    authMessage.hidden = false;
}

const params = new URLSearchParams(window.location.search);
const requestedMode = ['register', 'verify'].includes(params.get('mode')) ? params.get('mode') : 'login';
setMode(requestedMode);

const status = params.get('status');
const statusMessage = statusMessages[status];
if (statusMessage) {
    const successStatuses = ['verification-sent', 'verified', 'already-verified'];
    showMessage(statusMessage, successStatuses.includes(status));
}

const verificationEmail = params.get('email') || '';
const verifyEmailInput = document.querySelector('#verifyEmail');
const resendEmailInput = document.querySelector('#resendEmail');
verifyEmailInput.value = verificationEmail;
resendEmailInput.value = verificationEmail;
verifyEmailInput.addEventListener('input', () => {
    resendEmailInput.value = verifyEmailInput.value.trim();
});

document.querySelector('#showRegister').addEventListener('click', (event) => {
    event.preventDefault();
    history.replaceState(null, '', 'index.html?mode=register');
    authMessage.hidden = true;
    setMode('register');
});

document.querySelector('#showLogin').addEventListener('click', (event) => {
    event.preventDefault();
    history.replaceState(null, '', 'index.html?mode=login');
    authMessage.hidden = true;
    setMode('login');
});

document.querySelector('#showLoginFromVerify').addEventListener('click', (event) => {
    event.preventDefault();
    history.replaceState(null, '', 'index.html?mode=login');
    authMessage.hidden = true;
    setMode('login');
});

for (const form of [loginForm, registerForm, verifyForm, resendForm]) {
    form.addEventListener('submit', (event) => {
        const tokenField = form.querySelector('[data-csrf-token]');
        if (!tokenField.value) {
            event.preventDefault();
            showMessage('Sesi keamanan belum siap. Muat ulang halaman dan coba lagi.');
        }
    });
}

function addRegionOptions(select, regions, placeholder) {
    select.replaceChildren(new Option(placeholder, ''));
    for (const region of regions) {
        select.add(new Option(region.name, region.code));
    }
}

function setRegionStatus(message, state = '') {
    regionStatus.textContent = message;
    if (state) {
        regionStatus.dataset.state = state;
    } else {
        delete regionStatus.dataset.state;
    }
}

async function fetchRegions(url, options = {}) {
    const response = await fetch(url, {
        ...options,
        cache: 'no-store',
        headers: { Accept: 'application/json' }
    });
    if (!response.ok) {
        throw new Error(`API wilayah merespons ${response.status}.`);
    }

    const payload = await response.json();
    if (!Array.isArray(payload.data) || payload.data.length === 0 || !payload.data.every(
        (region) => region && typeof region.code === 'string' && typeof region.name === 'string'
    )) {
        throw new Error('Format data wilayah tidak valid.');
    }

    return payload.data;
}

async function loadProvinces() {
    try {
        const provinces = await fetchRegions('regions.php?type=provinces');
        addRegionOptions(provinceSelect, provinces, 'Pilih provinsi');
        provinceSelect.disabled = false;
        setRegionStatus('Daftar wilayah dimuat dari API Wilayah.id.');
    } catch (error) {
        console.error('Wilayah.id province request failed:', error);
        provinceSelect.replaceChildren(new Option('Daftar provinsi tidak tersedia', ''));
        setRegionStatus('Tidak dapat memuat provinsi. Periksa koneksi internet lalu muat ulang halaman.', 'error');
    }
}

provinceSelect.addEventListener('change', async () => {
    provinceNameInput.value = provinceSelect.selectedOptions[0]?.textContent || '';
    regencyNameInput.value = '';
    regencySelect.disabled = true;
    regencySelect.replaceChildren(new Option('Memuat kabupaten/kota...', ''));
    regencyRequest?.abort();

    if (!provinceSelect.value) {
        regencySelect.replaceChildren(new Option('Pilih provinsi terlebih dahulu', ''));
        return;
    }

    regencyRequest = new AbortController();
    const request = regencyRequest;
    try {
        const regencies = await fetchRegions(
            `regions.php?province=${encodeURIComponent(provinceSelect.value)}`,
            { signal: request.signal }
        );
        if (request.signal.aborted) {
            return;
        }

        addRegionOptions(regencySelect, regencies, 'Pilih kabupaten/kota');
        regencySelect.disabled = false;
        setRegionStatus('Pilih kabupaten atau kota sesuai domisili.');
    } catch (error) {
        if (request.signal.aborted) {
            return;
        }
        console.error('Wilayah.id regency request failed:', error);
        regencySelect.replaceChildren(new Option('Daftar kabupaten/kota tidak tersedia', ''));
        setRegionStatus('Kabupaten/kota gagal dimuat. Pilih ulang provinsi untuk mencoba kembali.', 'error');
    }
});

regencySelect.addEventListener('change', () => {
    regencyNameInput.value = regencySelect.selectedOptions[0]?.textContent || '';
});

registerForm.addEventListener('submit', (event) => {
    if (!provinceSelect.value || !regencySelect.value || !provinceNameInput.value || !regencyNameInput.value) {
        event.preventDefault();
        showMessage('Pilih provinsi dan kabupaten/kota dari daftar sebelum membuat akun.');
        (!provinceSelect.value ? provinceSelect : regencySelect).focus();
    }
});

async function initializeAuthPage() {
    try {
        const response = await fetch('session-info.php', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
        });
        if (!response.ok) {
            throw new Error('Informasi sesi tidak dapat dimuat.');
        }

        const session = await response.json();
        if (typeof session.csrfToken !== 'string' || typeof session.authenticated !== 'boolean') {
            throw new Error('Respons sesi tidak valid.');
        }

        for (const tokenField of document.querySelectorAll('[data-csrf-token]')) {
            tokenField.value = session.csrfToken;
        }

        if (session.authenticated) {
            window.location.replace('app.php');
        }
    } catch (error) {
        showMessage('Tidak dapat memulai sesi login. Pastikan Apache PHP berjalan di XAMPP, lalu muat ulang halaman.');
    }
}

initializeAuthPage();
loadProvinces();
