(function () {
    'use strict';

    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));
    const safeStorage = {
        get(key) { try { return localStorage.getItem(key); } catch (error) { return null; } },
        set(key, value) { try { localStorage.setItem(key, value); } catch (error) { /* storage unavailable */ }
        },
    };

    /* ---------- Login tabs ---------- */
    const authTabs = $$('[data-tab]');
    const authPanels = $$('[data-panel]');
    authTabs.forEach((tab, index) => {
        tab.addEventListener('click', () => {
            authTabs.forEach((item) => {
                const active = item === tab;
                item.classList.toggle('active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
                item.tabIndex = active ? 0 : -1;
            });
            authPanels.forEach((panel) => panel.classList.toggle('hidden', panel.dataset.panel !== tab.dataset.tab));
        });
        tab.addEventListener('keydown', (event) => {
            let nextIndex = index;
            if (event.key === 'ArrowRight') nextIndex = (index + 1) % authTabs.length;
            else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + authTabs.length) % authTabs.length;
            else if (event.key === 'Home') nextIndex = 0;
            else if (event.key === 'End') nextIndex = authTabs.length - 1;
            else return;
            event.preventDefault();
            authTabs[nextIndex].focus();
            authTabs[nextIndex].click();
        });
    });

    /* ---------- Local-time greeting ---------- */
    const timeGreeting = document.querySelector('[data-time-greeting]');
    if (timeGreeting) {
        const updateTimeGreeting = () => {
            const hour = new Date().getHours();
            timeGreeting.textContent = hour < 12
                ? 'Good morning'
                : (hour < 18 ? 'Good afternoon' : 'Good evening');
        };
        updateTimeGreeting();
        window.setInterval(updateTimeGreeting, 60 * 1000);
    }

    /* ---------- Theme ---------- */
    const themeToggle = document.querySelector('[data-theme-toggle]');
    function updateThemeControl(theme) {
        if (!themeToggle) return;
        const label = theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
        themeToggle.setAttribute('aria-label', label);
        themeToggle.setAttribute('title', label);
    }
    updateThemeControl(document.documentElement.dataset.theme || 'light');
    themeToggle?.addEventListener('click', () => {
        const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = nextTheme;
        safeStorage.set('alumni-theme', nextTheme);
        updateThemeControl(nextTheme);
    });

    /* ---------- Dashboard views (tabs with memory) ---------- */
    const viewNav = document.querySelector('[data-views]');
    if (viewNav) {
        const buttons = $$('[data-view]', viewNav);
        const panels = $$('[data-view-panel]');
        const names = buttons.map((button) => button.dataset.view);
        const storageKey = 'alumni-view-' + (viewNav.getAttribute('aria-label') || 'portal');

        function showView(name, persist = true) {
            if (!names.includes(name)) name = names[0];
            buttons.forEach((button) => {
                const active = button.dataset.view === name;
                button.classList.toggle('active', active);
                button.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach((panel) => panel.classList.toggle('hidden', panel.dataset.viewPanel !== name));
            if (persist) {
                safeStorage.set(storageKey, name);
                if (history.replaceState) history.replaceState(null, '', location.pathname + location.search + '#' + name);
            }
        }

        const fromHash = location.hash.replace('#', '');
        const initial = names.includes(fromHash) ? fromHash
            : (names.includes(viewNav.dataset.initialView) ? viewNav.dataset.initialView
                : (names.includes(safeStorage.get(storageKey)) ? safeStorage.get(storageKey) : names[0]));
        showView(initial, false);

        buttons.forEach((button) => button.addEventListener('click', () => showView(button.dataset.view)));
        $$('[data-view-link]').forEach((link) => link.addEventListener('click', () => {
            showView(link.dataset.viewLink);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }));
        window.addEventListener('hashchange', () => {
            const name = location.hash.replace('#', '');
            if (names.includes(name)) showView(name, false);
        });

        // Print always shows the printable panels.
        window.addEventListener('beforeprint', () => panels.forEach((panel) => {
            if (panel.classList.contains('hidden')) panel.dataset.wasHidden = '1';
        }));
        window.addEventListener('afterprint', () => panels.forEach((panel) => delete panel.dataset.wasHidden));
    }

    /* ---------- Toasts ---------- */
    $$('.toast').forEach((toast) => {
        const dismiss = () => {
            toast.classList.add('leaving');
            setTimeout(() => toast.remove(), 250);
        };
        toast.querySelector('.toast-close')?.addEventListener('click', dismiss);
        if (!toast.classList.contains('toast-error')) setTimeout(dismiss, 6000);
    });

    /* ---------- Password show/hide + strength meter ---------- */
    $$('input[type="password"]').forEach((input) => {
        const wrap = document.createElement('span');
        wrap.className = 'password-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'password-toggle';
        toggle.textContent = 'Show';
        toggle.setAttribute('aria-label', 'Show password');
        toggle.addEventListener('click', () => {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            toggle.textContent = show ? 'Hide' : 'Show';
            toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
        wrap.appendChild(toggle);

        const isCreating = input.hasAttribute('data-strength')
            || (input.name === 'password' && input.closest('[data-panel="register"]'));
        if (isCreating) {
            const meter = document.createElement('span');
            meter.className = 'strength';
            meter.innerHTML = '<span class="strength-bar"><i></i></span><small class="strength-text"></small>';
            wrap.insertAdjacentElement('afterend', meter);
            const bar = meter.querySelector('i');
            const text = meter.querySelector('.strength-text');
            input.addEventListener('input', () => {
                const value = input.value;
                let score = 0;
                if (value.length >= 10) score++;
                if (value.length >= 14) score++;
                if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
                if (/\d/.test(value)) score++;
                if (/[^A-Za-z0-9]/.test(value)) score++;
                if (!value) score = 0;
                const labels = ['', 'Weak', 'Fair', 'Good', 'Strong', 'Excellent'];
                bar.style.width = (score * 20) + '%';
                bar.dataset.level = String(score);
                text.textContent = labels[score];
            });
        }
    });

    /* ---------- Tracer form ---------- */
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
        const alignment = tracerForm.querySelector('[data-alignment-field]');
        if (alignment) {
            const eligible = tracerForm.dataset.canAlign === '1' && Object.prototype.hasOwnProperty.call(exitFieldLabels, exitSelect.value);
            const checkbox = alignment.querySelector('input');
            alignment.hidden = !eligible;
            checkbox.disabled = !eligible;
            if (!eligible) checkbox.checked = false;
        }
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

    if (tracerForm) {
        let responses = {};
        try { responses = JSON.parse(tracerForm.dataset.responses || '{}') || {}; } catch (error) { responses = {}; }
        const yearSelect = tracerForm.querySelector('[data-survey-year]');
        const field = (name) => tracerForm.querySelector(`[name="${name}"]`);

        function fillForYear() {
            const data = responses[yearSelect.value];
            field('k12_exit').value = data?.k12_exit || '';
            field('institution_or_company').value = data?.institution_or_company || '';
            field('course_or_job_title').value = data?.course_or_job_title || '';
            field('is_strand_aligned').checked = Boolean(Number(data?.is_strand_aligned || 0));
            field('notes').value = data?.notes || '';
            updateTracerFields();
        }
        yearSelect?.addEventListener('change', fillForYear);
    }
    updateTracerFields();

    /* ---------- Misc form behavior ---------- */
    $$('[data-auto-submit]').forEach((select) => {
        select.addEventListener('change', () => select.form?.requestSubmit());
    });

    $$('select[name="exit_level"]').forEach((select) => {
        const strandField = select.form?.querySelector('[data-shs-field]');
        const strandInput = strandField?.querySelector('input, select, textarea');
        const updateStrandField = () => {
            const applies = select.value === 'SHS_Graduate';
            if (strandField) strandField.hidden = !applies;
            if (strandInput) {
                strandInput.required = applies;
                strandInput.disabled = !applies;
            }
        };
        select.addEventListener('change', updateStrandField);
        updateStrandField();
    });

    $$('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
        });
    });

    // Prevent double submits and show progress.
    $$('form[method="post"]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            const submit = form.querySelector('button[type="submit"]');
            if (!submit) return;
            setTimeout(() => {
                submit.disabled = true;
                submit.classList.add('is-loading');
            }, 0);
        });
    });

    // Character counters on long text fields.
    $$('textarea[maxlength]').forEach((area) => {
        const counter = document.createElement('small');
        counter.className = 'char-counter';
        area.insertAdjacentElement('afterend', counter);
        const update = () => { counter.textContent = `${area.value.length} / ${area.maxLength}`; };
        area.addEventListener('input', update);
        update();
    });

    $$('[data-print]').forEach((button) => button.addEventListener('click', () => window.print()));

    /* ---------- Live table filter ---------- */
    $$('[data-table-filter]').forEach((input) => {
        const table = document.querySelector(input.dataset.tableFilter);
        if (!table) return;
        input.addEventListener('input', () => {
            const term = input.value.trim().toLowerCase();
            $$('tbody tr', table).forEach((row) => {
                if (row.querySelector('td.empty')) return;
                row.hidden = term !== '' && !row.textContent.toLowerCase().includes(term);
            });
        });
    });

    /* ---------- Bulletin chips + search ---------- */
    $$('[data-chip-group]').forEach((group) => {
        const section = group.closest('section');
        const cards = $$('[data-card-list] .opportunity-card', section);
        const emptyNote = section.querySelector('[data-card-empty]');
        const search = group.querySelector('[data-card-filter]');
        let category = '';
        const apply = () => {
            const term = (search?.value || '').trim().toLowerCase();
            let visible = 0;
            cards.forEach((card) => {
                const match = (category === '' || card.dataset.category === category)
                    && (term === '' || (card.dataset.search || '').includes(term));
                card.hidden = !match;
                if (match) visible++;
            });
            emptyNote?.classList.toggle('hidden', visible > 0 || cards.length === 0);
        };
        $$('[data-chip]', group).forEach((chip) => chip.addEventListener('click', () => {
            $$('[data-chip]', group).forEach((item) => item.classList.remove('active'));
            chip.classList.add('active');
            category = chip.dataset.chip;
            apply();
        }));
        search?.addEventListener('input', apply);
    });

    /* ---------- Copy helpers ---------- */
    function copyText(text, button, doneLabel) {
        const done = () => {
            const original = button.textContent;
            button.textContent = doneLabel;
            setTimeout(() => { button.textContent = original; }, 1800);
        };
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(() => fallbackCopy(text, done));
        } else {
            fallbackCopy(text, done);
        }
    }
    function fallbackCopy(text, done) {
        const area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try { document.execCommand('copy'); done(); } catch (error) { /* ignore */ }
        area.remove();
    }
    $$('[data-copy]').forEach((button) => button.addEventListener('click', () => copyText(button.dataset.copy, button, 'Copied ✓')));
    $$('[data-copy-emails]').forEach((button) => button.addEventListener('click', () => {
        const table = document.querySelector(button.dataset.copyEmails);
        const emails = $$('[data-email]', table).filter((cell) => !cell.closest('tr').hidden).map((cell) => cell.textContent.trim());
        copyText(emails.join(', '), button, `Copied ${emails.length} ✓`);
    }));

    /* ---------- Keyboard shortcut: "/" focuses the search box ---------- */
    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
        const tag = (event.target.tagName || '').toLowerCase();
        if (['input', 'textarea', 'select'].includes(tag)) return;
        const search = $$('[data-search-input]').find((input) => input.offsetParent !== null);
        if (search) {
            event.preventDefault();
            search.focus();
        }
    });
})();
