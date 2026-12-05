const loginForm = document.querySelector('#loginForm');
const registerForm = document.querySelector('#registerForm');
const verifyForm = document.querySelector('#verifyForm');
const verifyModal = document.querySelector('#verifyModal');
const verifyMessage = document.querySelector('#verifyMessage');
const loginSwitch = document.querySelector('#loginSwitch');
const registerSwitch = document.querySelector('#registerSwitch');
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
    verified: 'Email berhasil diverifikasi. Akun berhasil dibuat. Silakan masuk.',
    'already-verified': 'Email ini sudah terverifikasi. Silakan masuk.',
    'verification-invalid': 'Kode OTP tidak benar atau sudah tidak berlaku. Periksa kode atau kirim ulang.',
    'verification-expired': 'Kode OTP sudah kedaluwarsa. Minta kode baru.',
    'verification-attempts': 'Batas percobaan kode tercapai. Minta kode baru.',
    'verification-missing': 'Kode OTP tidak ditemukan. Minta kode baru.',
    'verification-cooldown': 'Tunggu satu menit sebelum meminta kode baru.',
    'verification-rate-limit': 'Batas pengiriman kode harian tercapai. Coba lagi besok.',
    'otp-sent': 'Kode OTP telah dikirim ke email Anda.',
    'otp-invalid': 'Kode OTP tidak benar. Periksa kembali kode yang diterima.',
    'otp-expired': 'Kode OTP sudah kedaluwarsa. Kirim ulang kode untuk mencoba kembali.',
    'otp-locked': 'Batas 5 percobaan tercapai. Kirim ulang kode untuk mencoba kembali.',
    'otp-resend-wait': 'Tunggu hingga hitung mundur selesai sebelum mengirim ulang kode.',
    'mail-failed': 'Kode verifikasi gagal dikirim. Periksa pengaturan email server.',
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
    loginForm.hidden = registering;
    registerForm.hidden = !registering;
    loginSwitch.hidden = registering;
    registerSwitch.hidden = !registering;
    document.querySelector('#formEyebrow').textContent =
        registering ? 'MULAI DARI SINI' : 'SELAMAT DATANG KEMBALI';
    document.querySelector('#formTitle').textContent =
        registering ? 'Buat akun Tilik' : 'Masuk ke Tilik';
    document.querySelector('#formDescription').textContent = registering
        ? 'Daftar untuk masuk ke ruang kerja pemeriksa kemiripan.'
        : 'Masuk untuk melanjutkan pemeriksaan naskah Anda.';
}

function showMessage(message, success = false) {
    authMessage.textContent = message;
    authMessage.classList.toggle('success-message', success);
    authMessage.hidden = false;
}

const params = new URLSearchParams(window.location.search);
const requestedMode = ['register', 'verify'].includes(params.get('mode')) ? params.get('mode') : 'login';
setMode(requestedMode === 'verify' ? 'login' : requestedMode);

const status = params.get('status');
const statusMessage = statusMessages[status];
if (statusMessage) {
    const successStatuses = ['verification-sent', 'otp-sent', 'verified', 'already-verified'];
    showMessage(statusMessage, successStatuses.includes(status));
}

let resendCountdown;

function startOtpResendCountdown(seconds = 60) {
    const button = document.querySelector('#resendOtpButton');
    let remaining = Math.max(1, Math.min(60, Number(seconds) || 60));
    if (resendCountdown) {
        window.clearInterval(resendCountdown);
    }
    button.disabled = true;
    button.firstChild.nodeValue = `Kirim ulang kode (${remaining})`;

    resendCountdown = window.setInterval(() => {
        remaining -= 1;
        if (remaining <= 0) {
            window.clearInterval(resendCountdown);
            button.disabled = false;
            button.firstChild.nodeValue = 'Kirim ulang kode';
            return;
        }
        button.firstChild.nodeValue = `Kirim ulang kode (${remaining})`;
    }, 1000);
}

function showVerifyMessage(message, success = false) {
    verifyMessage.textContent = message;
    verifyMessage.classList.toggle('success-message', success);
    verifyMessage.hidden = false;
}

function openVerifyModal(emailMasked, resendAfter = 60) {
    document.querySelector('#verificationEmailStatus').textContent = emailMasked;
    document.querySelector('#verificationCode').value = '';
    verifyMessage.hidden = true;
    authMessage.hidden = true;
    verifyModal.hidden = false;
    document.body.classList.add('verify-modal-open');
    startOtpResendCountdown(resendAfter);
    document.querySelector('#verificationCode').focus();
}

function closeVerifyModal() {
    verifyModal.hidden = true;
    document.body.classList.remove('verify-modal-open');
    if (resendCountdown) {
        window.clearInterval(resendCountdown);
        resendCountdown = undefined;
    }
    registerForm.querySelector('button[type="submit"]').focus();
}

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

for (const form of [loginForm, registerForm]) {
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

registerForm.addEventListener('submit', async (event) => {
    if (event.defaultPrevented) {
        return;
    }

    if (!provinceSelect.value || !regencySelect.value || !provinceNameInput.value || !regencyNameInput.value) {
        event.preventDefault();
        showMessage('Pilih provinsi dan kabupaten/kota dari daftar sebelum membuat akun.');
        (!provinceSelect.value ? provinceSelect : regencySelect).focus();
        return;
    }

    event.preventDefault();
    const submitButton = registerForm.querySelector('button[type="submit"]');
    const originalLabel = submitButton.firstChild.nodeValue;
    const csrfToken = registerForm.querySelector('[data-csrf-token]').value;
    submitButton.disabled = true;
    submitButton.firstChild.nodeValue = 'Mengirim kode…';

    try {
        const response = await fetch(registerForm.getAttribute('action'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'fetch',
                'X-CSRF-Token': csrfToken
            },
            body: new FormData(registerForm)
        });
        const payload = await response.json();

        if (payload.email_masked && !payload.ok) {
            history.replaceState(null, '', 'index.html?mode=verify');
            openVerifyModal(payload.email_masked, payload.resend_after);
            showVerifyMessage(payload.error || statusMessages['mail-failed']);
            return;
        }
        if (!response.ok || payload.ok !== true || typeof payload.email_masked !== 'string') {
            throw new Error(payload.error || 'Pendaftaran tidak dapat diproses. Coba lagi.');
        }

        history.replaceState(null, '', 'index.html?mode=verify');
        openVerifyModal(payload.email_masked, payload.resend_after);
    } catch (error) {
        showMessage(error.message || 'Pendaftaran tidak dapat diproses. Coba lagi.');
    } finally {
        submitButton.disabled = false;
        submitButton.firstChild.nodeValue = originalLabel;
    }
});

document.querySelector('#verificationCode').addEventListener('input', (event) => {
    event.currentTarget.value = event.currentTarget.value.replace(/\D/g, '').slice(0, 6);
});

verifyForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const code = document.querySelector('#verificationCode').value;
    if (!/^\d{6}$/.test(code)) {
        showVerifyMessage('Masukkan kode OTP 6 digit yang valid.');
        return;
    }

    const submitButton = document.querySelector('#verifySubmitButton');
    submitButton.disabled = true;
    try {
        const csrfToken = verifyForm.querySelector('[data-csrf-token]').value;
        const response = await fetch('verify-otp.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({ code })
        });
        const payload = await response.json();
        if (!response.ok || payload.ok !== true) {
            showVerifyMessage(payload.error || 'Kode OTP tidak dapat diverifikasi. Coba lagi.');
            return;
        }

        closeVerifyModal();
        document.querySelector('#verificationCode').value = '';
        history.replaceState(null, '', 'index.html?mode=login&status=verified');
        setMode('login');
        showMessage(statusMessages.verified, true);
    } catch (error) {
        showVerifyMessage(error.message || 'Kode OTP tidak dapat diverifikasi. Coba lagi.');
    } finally {
        submitButton.disabled = false;
    }
});

document.querySelector('#resendOtpButton').addEventListener('click', async () => {
    const button = document.querySelector('#resendOtpButton');
    button.disabled = true;
    startOtpResendCountdown(60);

    try {
        const csrfToken = verifyForm.querySelector('[data-csrf-token]').value;
        const response = await fetch('resend-otp.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({})
        });
        const payload = await response.json();
        if (!response.ok || payload.ok !== true) {
            if (response.status === 429) {
                startOtpResendCountdown(payload.resend_after);
            }
            showVerifyMessage(payload.error || 'Kode OTP gagal dikirim ulang.');
            return;
        }

        startOtpResendCountdown(payload.resend_after);
        showVerifyMessage('Kode OTP baru telah dikirim ke email Anda.', true);
    } catch (error) {
        showVerifyMessage(error.message || 'Kode OTP gagal dikirim ulang.');
    }
});

document.querySelector('#closeVerifyModal').addEventListener('click', closeVerifyModal);
document.querySelector('[data-close-verify]').addEventListener('click', closeVerifyModal);
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !verifyModal.hidden) {
        closeVerifyModal();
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
        } else if (requestedMode === 'verify') {
            const response = await fetch('verify-otp.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-Token': session.csrfToken
                }
            });
            if (response.status === 401) {
                window.location.replace('index.html?mode=register');
                return;
            }
            if (!response.ok) {
                throw new Error('Informasi sesi verifikasi tidak dapat dimuat.');
            }

            const pending = await response.json();
            if (typeof pending.email_masked !== 'string') {
                throw new Error('Alamat email verifikasi tidak valid.');
            }
            openVerifyModal(pending.email_masked, 60);
            if (status === 'mail-failed') {
                showVerifyMessage(statusMessages['mail-failed']);
            }
        }
    } catch (error) {
        showMessage('Tidak dapat memulai sesi login. Pastikan Apache PHP berjalan di XAMPP, lalu muat ulang halaman.');
    }
}

initializeAuthPage();
loadProvinces();
