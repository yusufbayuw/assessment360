const form = document.querySelector('[data-autosave]');

if (form) {
    const status = form.querySelector('[data-save-status]');
    const revision = form.elements.revision;
    const submit = form.querySelector('[type=submit]');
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
        const answers = {};
        const answers_na = {};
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

    const save = async () => {
        if (!dirty || inFlight || conflicted) return;
        dirty = false;
        inFlight = true;
        status.textContent = 'Menyimpan draf…';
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
                status.textContent = 'Draf tersimpan';
            } else if ([401, 403, 409, 419, 423].includes(response.status)) {
                conflicted = true;
                status.textContent = 'Draf tidak tersimpan karena sesi, periode, atau jawaban berubah. Muat ulang halaman.';
            } else {
                status.textContent = 'Draf belum tersimpan. Periksa jawaban atau coba lagi.';
            }
        } catch {
            status.textContent = 'Koneksi terganggu. Ubah jawaban untuk mencoba menyimpan kembali.';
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

        dirty = true;
        window.clearTimeout(timer);
        timer = window.setTimeout(save, 650);
    });

    form.addEventListener('submit', (event) => {
        window.clearTimeout(timer);
        if (inFlight || conflicted) event.preventDefault();
    });
}
