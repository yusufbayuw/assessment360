function syncNumber(question, fromSlider = false) {
    const wrapper = question.querySelector('[data-number-answer]');
    if (!wrapper) return;
    const input = wrapper.querySelector('[data-number-input]');
    const slider = wrapper.querySelector('[data-number-slider]');
    const status = wrapper.querySelector('[data-number-status]');
    const error = wrapper.querySelector('[data-number-error]');

    if (fromSlider) input.value = slider.value;
    const invalid = input.validity.badInput || input.validity.rangeUnderflow || input.validity.rangeOverflow;
    const answered = input.value !== '' && !invalid && Number.isFinite(input.valueAsNumber);
    wrapper.dataset.empty = String(!answered);
    const disabled = question.querySelector('.question-control').disabled;
    error.hidden = !invalid || disabled;
    if (invalid && !disabled) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');

    if (answered) {
        if (!fromSlider) slider.value = input.value;
        slider.removeAttribute('aria-valuetext');
        status.textContent = 'Nilai terisi';
    } else {
        if (!invalid) slider.value = slider.defaultValue;
        slider.setAttribute('aria-valuetext', invalid ? 'Nilai belum valid' : 'Belum dijawab');
        status.textContent = invalid ? 'Nilai belum valid' : 'Belum dijawab';
    }
}

function syncQuestion(question, target = null) {
    const controls = question.querySelector('.question-control');
    if (!controls) return;
    controls.disabled = question.querySelector('[data-not-applicable]')?.checked ?? false;
    syncNumber(question, target?.matches('[data-number-slider]') ?? false);
    const text = question.querySelector('[data-text-answer]');
    const count = question.querySelector('[data-text-count]');
    if (text && count) {
        count.textContent = text.value.length + '/' + text.maxLength + ' karakter';
        if (text instanceof HTMLTextAreaElement && target === text) {
            text.style.height = 'auto';
            text.style.height = Math.min(text.scrollHeight + 2, 384) + 'px';
        }
    }
    const choices = question.querySelector('[data-choice-count]');
    if (choices) {
        choices.textContent = question.querySelectorAll('[data-multiple-options] input:checked').length + ' pilihan dipilih';
    }
}

// Capture before the portal's form listener serializes answers. The range input
// has no name: the numeric input is the sole submitted value, including decimals.
document.addEventListener('input', event => {
    const question = event.target.closest?.('[data-question]');
    if (question) syncQuestion(question, event.target);
}, true);

// Clicking the initial thumb without moving it is still an intentional answer.
document.addEventListener('pointerup', event => {
    if (!event.target.matches?.('[data-number-slider]') || event.target.matches(':disabled')) return;
    const input = event.target.closest('[data-number-answer]').querySelector('[data-number-input]');
    if (input.value === '' && !input.validity.badInput) {
        event.target.dispatchEvent(new Event('input', { bubbles: true }));
    }
});
document.addEventListener('keydown', event => {
    if (!event.target.matches?.('[data-number-slider]') || event.target.matches(':disabled')) return;
    if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown'].includes(event.key)) return;
    const slider = event.target;
    requestAnimationFrame(() => {
        const input = slider.closest('[data-number-answer]')?.querySelector('[data-number-input]');
        if (input && input.value === '' && !input.validity.badInput && !slider.matches(':disabled')) {
            slider.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
});

document.addEventListener('click', event => {
    const reset = event.target.closest?.('[data-preview-reset]');
    const preview = reset?.closest('[data-question-preview]');
    if (!preview) return;
    for (const question of preview.querySelectorAll('[data-question]')) {
        for (const input of question.querySelectorAll('input, select, textarea')) {
            if (['radio', 'checkbox'].includes(input.type)) input.checked = false;
            else if (input.type === 'range') input.value = input.defaultValue;
            else input.value = '';
        }
        syncQuestion(question);
    }
});

for (const question of document.querySelectorAll('[data-question]')) syncQuestion(question);
