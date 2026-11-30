document.querySelectorAll('[data-tab]').forEach((tab) => {
    tab.addEventListener('click', () => {
        document.querySelectorAll('[data-tab]').forEach((item) => item.classList.remove('active'));
        document.querySelectorAll('[data-panel]').forEach((panel) => panel.classList.add('hidden'));
        tab.classList.add('active');
        document.querySelector(`[data-panel="${tab.dataset.tab}"]`)?.classList.remove('hidden');
    });
});

const themeToggle = document.querySelector('[data-theme-toggle]');

function updateThemeControl(theme) {
    if (!themeToggle) return;
    const isDark = theme === 'dark';
    themeToggle.setAttribute('aria-label', isDark ? 'Switch to light mode' : 'Switch to dark mode');
    themeToggle.setAttribute('title', isDark ? 'Switch to light mode' : 'Switch to dark mode');
}

updateThemeControl(document.documentElement.dataset.theme || 'light');

themeToggle?.addEventListener('click', () => {
    const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = nextTheme;
    try {
        localStorage.setItem('alumni-theme', nextTheme);
    } catch (error) {
        updateThemeControl(nextTheme);
    }
    updateThemeControl(nextTheme);
});

const tracerForm = document.querySelector('[data-tracer-form]');
const exitSelect = tracerForm?.querySelector('[data-exit-select]');
const exitFieldLabels = {
    Higher_Education: ['University / college', 'Degree or course'],
    Employment: ['Company or employer', 'Position / job title'],
    Entrepreneurship: ['Business name', 'Business type or role'],
    Middle_Level_Skills: ['Training provider', 'Qualification or skill'],
};

function updateTracerFields() {
    if (!tracerForm || !exitSelect) return;
    const labels = exitFieldLabels[exitSelect.value] || ['Institution or provider', 'Course or role'];
    const institutionLabel = tracerForm.querySelector('[data-institution-label]');
    const outcomeLabel = tracerForm.querySelector('[data-outcome-label]');
    if (institutionLabel) institutionLabel.textContent = labels[0];
    if (outcomeLabel) outcomeLabel.textContent = labels[1];
    tracerForm.querySelectorAll('[data-exit-fields]').forEach((group) => {
        const supportedExits = group.dataset.exitFields.split(/\s+/);
        const visible = supportedExits.includes(exitSelect.value);
        group.hidden = !visible;
        group.querySelectorAll('[data-exit-required]').forEach((field) => {
            field.required = visible;
            field.disabled = !visible;
        });
    });
}

exitSelect?.addEventListener('change', updateTracerFields);
updateTracerFields();

document.querySelectorAll('[data-auto-submit]').forEach((select) => {
    select.addEventListener('change', () => select.form?.requestSubmit());
});

document.querySelectorAll('select[name="exit_level"]').forEach((select) => {
    const strandField = select.form?.querySelector('[data-shs-field]');
    const updateStrandField = () => {
        if (strandField) strandField.hidden = select.value !== 'SHS_Graduate';
    };
    select.addEventListener('change', updateStrandField);
    updateStrandField();
});

document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
});

document.querySelectorAll('[data-print]').forEach((button) => {
    button.addEventListener('click', () => window.print());
});
