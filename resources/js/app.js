const passwordToggle = document.querySelector('[data-password-toggle]');

if (passwordToggle) {
    const password = document.getElementById(passwordToggle.getAttribute('aria-controls'));
    passwordToggle.hidden = false;
    passwordToggle.addEventListener('click', () => {
        const showing = password.type === 'text';
        password.type = showing ? 'password' : 'text';
        passwordToggle.textContent = showing ? 'Lihat' : 'Sembunyikan';
    });
}

const form = document.querySelector('[data-autosave]');

if (form) {
    const status = form.querySelector('[data-save-status]');
    const revision = form.elements.revision;
    const submit = form.querySelector('[type=submit]');
    const retry = form.querySelector('[data-save-retry]');
    const answered = form.querySelector('[data-answered]');
    const progress = form.querySelector('[data-answer-progress]');
    let timer = null;
    let inFlight = false;
    let dirty = false;
    let conflicted = false;

    const updateNotApplicable = (question) => {
        const disabled = question.querySelector('[data-not-applicable]')?.checked ?? false;
        for (const input of question.querySelectorAll('.question-control input, .question-control textarea, .question-control select')) {
            input.disabled = disabled;
        }
    };

    for (const question of form.querySelectorAll('[data-question]')) {
        updateNotApplicable(question);
    }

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
        answered.textContent = completed.size;
        progress.value = completed.size;
    };

    const setSaveStatus = (message, state = 'normal', canRetry = false) => {
        status.textContent = message;
        status.parentElement.dataset.state = state;
        retry.hidden = !canRetry;
    };

    const save = async () => {
        if (!dirty || inFlight || conflicted) return;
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
                setSaveStatus('Draf tersimpan');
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
        const question = event.target.closest('[data-question]');
        if (question) updateNotApplicable(question);
        updateProgress(collect());

        dirty = true;
        window.clearTimeout(timer);
        timer = window.setTimeout(save, 650);
    });

    retry.addEventListener('click', () => {
        dirty = true;
        void save();
    });

    form.addEventListener('submit', (event) => {
        window.clearTimeout(timer);
        if (inFlight || conflicted) event.preventDefault();
    });
}
