import './question-controls.js';

const passwordToggle = document.querySelector('[data-password-toggle]');

if (passwordToggle) {
    const password = document.getElementById(passwordToggle.getAttribute('aria-controls'));
    passwordToggle.hidden = false;
    passwordToggle.addEventListener('click', () => {
        const showing = password.type === 'text';
        password.type = showing ? 'password' : 'text';
        passwordToggle.textContent = showing ? 'Lihat' : 'Sembunyikan';
        passwordToggle.setAttribute('aria-pressed', String(!showing));
    });
}

const form = document.querySelector('[data-autosave]');

if (form) {
    const status = form.querySelector('[data-save-status]');
    const revision = form.elements.revision;
    const submit = form.querySelector('[type=submit]');
    const retry = form.querySelector('[data-save-retry]');
    const mobileStatus = form.querySelector('[data-mobile-save-status]');
    const answered = form.querySelector('[data-answered]');
    const requiredAnswered = form.querySelector('[data-required-answered]');
    const requiredProgress = form.querySelector('[data-required-progress]');
    const requiredQuestions = [...form.querySelectorAll('[data-question][data-required="true"]')];
    const guide = document.querySelector('[data-dimension-guide]');
    if (guide && matchMedia('(max-width: 54rem)').matches) guide.open = false;
    const focusQuestion = id => {
        const question = document.getElementById(id);
        if (!question) return;
        question.focus({ preventScroll: true });
        question.scrollIntoView({ block: 'start' });
    };
    for (const link of form.querySelectorAll('[data-validation-target]')) {
        link.addEventListener('click', event => {
            event.preventDefault();
            focusQuestion(link.hash.slice(1));
        });
    }
    const firstError = form.querySelector('.has-question-error');
    if (firstError) requestAnimationFrame(() => focusQuestion(firstError.id));
    let timer = null;
    let inFlight = false;
    let dirty = false;
    let conflicted = false;
    let unsaved = false;
    const warnBeforeLeaving = event => {
        if (!unsaved) return;
        event.preventDefault();
        event.returnValue = true;
    };
    const markUnsaved = value => {
        unsaved = value;
        if (value) window.addEventListener('beforeunload', warnBeforeLeaving);
        else window.removeEventListener('beforeunload', warnBeforeLeaving);
    };

    const collect = () => {
        const answers = Object.create(null);
        const answers_na = Object.create(null);
        for (const [name, value] of new FormData(form)) {
            const entry = /^(answers|answers_na)\[([a-z][a-z0-9_-]*)\](\[\])?$/.exec(name);
            if (!entry) continue;
            const [, group, code, multi] = entry;
            if (group === 'answers_na') answers_na[code] = value;
            else if (multi) (answers[code] ??= []).push(value);
            else answers[code] = value;
        }
        return { revision: Number(revision.value), answers, answers_na };
    };

    const updateProgress = ({ answers, answers_na }) => {
        const completed = new Set(Object.keys(answers_na));
        for (const [code, value] of Object.entries(answers)) {
            if (Array.isArray(value) ? value.length > 0 : value.trim() !== '') completed.add(code);
        }
        for (const question of form.querySelectorAll('[data-question]')) {
            if (question.querySelector('[data-number-input]:invalid:not(:disabled)')) completed.delete(question.dataset.questionCode);
        }
        answered.textContent = completed.size;
        const requiredCount = requiredQuestions.filter(question => completed.has(question.dataset.questionCode)).length;
        requiredAnswered.textContent = requiredCount;
        if (requiredProgress) requiredProgress.value = requiredCount;
        for (const progress of guide?.querySelectorAll('[data-dimension-progress]') ?? []) {
            const section = document.getElementById(progress.closest('a').hash.slice(1));
            if (!section) continue;
            const requiredOnly = progress.dataset.requiredOnly === 'true';
            const tracked = [...section.querySelectorAll(requiredOnly ? '[data-question][data-required="true"]' : '[data-question]')];
            const count = tracked.filter(question => completed.has(question.dataset.questionCode)).length;
            progress.textContent = count + '/' + tracked.length + (requiredOnly ? ' wajib' : ' opsional');
        }
        return completed;
    };

    updateProgress(collect());

    const setSaveStatus = (message, state = 'normal', canRetry = false) => {
        status.textContent = message;
        if (mobileStatus) {
            mobileStatus.textContent = message;
            mobileStatus.dataset.state = state;
        }
        status.parentElement.dataset.state = state;
        retry.hidden = !canRetry;
    };

    const save = async () => {
        if (!dirty || inFlight || conflicted) return;
        if ([...form.querySelectorAll('[data-number-input]')].some(input => !input.matches(':disabled') && !input.validity.valid)) {
            dirty = false;
            setSaveStatus('Periksa rentang nilai sebelum menyimpan draf.', 'error');
            return;
        }
        dirty = false;
        inFlight = true;
        setSaveStatus('Menyimpan draf…');
        submit.disabled = true;

        try {
            const response = await fetch(form.dataset.autosave, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': form.elements._token.value,
                },
                body: JSON.stringify(collect()),
            });
            if (response.ok) {
                const data = await response.json();
                revision.value = data.revision;
                if (!dirty) markUnsaved(false);
                setSaveStatus(dirty ? 'Perubahan belum tersimpan…' : 'Draf tersimpan');
            } else if ([401, 403, 409, 419, 423].includes(response.status)) {
                conflicted = true;
                setSaveStatus('Draf tidak tersimpan karena sesi, periode, atau jawaban berubah. Muat ulang halaman.', 'error');
            } else if (response.status === 422) {
                setSaveStatus('Periksa format dan rentang jawaban.', 'error');
            } else {
                setSaveStatus('Draf belum tersimpan.', 'error', true);
            }
        } catch {
            setSaveStatus('Koneksi terganggu. Draf belum tersimpan.', 'error', true);
        } finally {
            inFlight = false;
            submit.disabled = conflicted;
            if (dirty) void save();
        }
    };

    form.addEventListener('input', (event) => {
        if (conflicted) return;
        const completed = updateProgress(collect());
        const question = event.target.closest('[data-question]');
        if (question?.classList.contains('has-question-error') && completed.has(question.dataset.questionCode)) {
            question.classList.remove('has-question-error');
            question.removeAttribute('aria-invalid');
            question.removeAttribute('aria-describedby');
            question.querySelector('[data-question-error]')?.remove();
            const summary = form.querySelector('[data-validation-summary]');
            const link = [...(summary?.querySelectorAll('[data-validation-target]') ?? [])].find(item => item.hash === '#' + question.id);
            link?.closest('li')?.remove();
            if (summary && !summary.querySelector('li')) summary.hidden = true;
            else if (summary) {
                const count = summary.querySelectorAll('[data-validation-target]').length;
                summary.querySelector('strong').textContent = count ? count + ' jawaban perlu diperiksa' : 'Periksa penilaian Anda';
            }
        }

        dirty = true;
        markUnsaved(true);
        setSaveStatus('Perubahan belum tersimpan…');
        window.clearTimeout(timer);
        timer = window.setTimeout(save, 650);
    });

    retry.addEventListener('click', () => {
        dirty = true;
        void save();
    });

    form.addEventListener('submit', (event) => {
        window.clearTimeout(timer);
        if (inFlight || conflicted) {
            event.preventDefault();
            return;
        }
        // The normal POST includes every current answer, including pending edits.
        markUnsaved(false);
    });
}
