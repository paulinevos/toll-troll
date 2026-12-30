(() => {
    const token = (type, text) => {
        const span = document.createElement('span');
        span.className = `json-${type}`;
        span.textContent = text;
        return span;
    };
    const jsonNode = (value, prefix = [], comma = '', depth = 0) => {
        const container = value !== null && typeof value === 'object';
        const entries = container ? Object.entries(value) : [];
        const array = Array.isArray(value);
        const opening = array ? '[' : '{';
        const closing = array ? ']' : '}';
        const row = document.createElement(container && entries.length ? 'details' : 'div');
        row.className = 'json-row';
        if (!container || !entries.length) {
            row.append(...prefix, container ? opening + closing : token(value === null ? 'null' : typeof value, JSON.stringify(value)), comma);
            return row;
        }

        row.open = depth < 2;
        const summary = document.createElement('summary');
        const preview = token('preview', ` ${entries.length} ${array ? (entries.length === 1 ? 'item' : 'items') : (entries.length === 1 ? 'key' : 'keys')} ${closing}${comma}`);
        summary.append(...prefix, opening, preview);
        const children = document.createElement('div');
        children.className = 'json-children';
        entries.forEach(([key, child], index) => {
            children.append(jsonNode(child, array ? [] : [token('key', JSON.stringify(key)), ': '], index < entries.length - 1 ? ',' : '', depth + 1));
        });
        row.append(summary, children, closing + comma);
        return row;
    };
    document.querySelectorAll('[data-json-source]').forEach(source => {
        let value;
        try {
            value = JSON.parse(source.textContent);
        } catch {
            return;
        }
        if (value === null || typeof value !== 'object') return;
        const viewer = document.createElement('div');
        viewer.className = 'json-viewer';
        viewer.setAttribute('role', 'region');
        viewer.setAttribute('aria-label', 'JSON source');
        viewer.tabIndex = 0;
        viewer.append(jsonNode(value));
        source.replaceWith(viewer);
    });

    const form = document.querySelector('.review-panel');
    const desktop = matchMedia('(min-width: 761px) and (hover: hover) and (pointer: fine)');
    const carousel = document.querySelector('[data-advice-carousel]');
    const cards = carousel ? [...carousel.querySelectorAll('[data-advice-card]')] : [];
    const updateShortcutHints = () => {
        document.querySelectorAll('[data-shortcuts], [data-advice-key]').forEach(element => { element.hidden = !desktop.matches; });
        carousel?.querySelectorAll('[data-advice-prev], [data-advice-next]').forEach(button => {
            if (desktop.matches) button.setAttribute('aria-keyshortcuts', button.hasAttribute('data-advice-prev') ? 'j' : 'k');
            else button.removeAttribute('aria-keyshortcuts');
        });
        const help = carousel?.querySelector('[data-advice-help]');
        if (help) help.hidden = !desktop.matches || !form || cards.length < 2;
    };
    desktop.addEventListener('change', updateShortcutHints);
    updateShortcutHints();
    if (cards.length) {
        let position = 0;
        const previous = carousel.querySelector('[data-advice-prev]');
        const next = carousel.querySelector('[data-advice-next]');
        const render = () => {
            cards.forEach((card, index) => {
                card.hidden = index !== position;
                card.setAttribute('aria-current', String(index === position));
            });
            previous.disabled = position === 0;
            next.disabled = position === cards.length - 1;
            carousel.querySelector('[data-advice-position]').textContent = `${position + 1} / ${cards.length}`;
        };
        const move = offset => {
            const focusedCard = document.activeElement.closest('[data-advice-card]');
            position = Math.max(0, Math.min(cards.length - 1, position + offset));
            render();
            // Do not leave keyboard focus in a slide that just became hidden.
            if (focusedCard?.hidden) cards[position].querySelector('button').focus({preventScroll: true});
        };
        previous.addEventListener('click', () => move(-1));
        next.addEventListener('click', () => move(1));
        carousel.classList.add('advice-enhanced');
        carousel.querySelector('[data-advice-controls]').hidden = cards.length < 2;
        render();

        document.addEventListener('keydown', event => {
            if (!desktop.matches || cards.length < 2 || event.defaultPrevented || event.repeat || event.isComposing
                || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
            const target = event.target;
            if (target.isContentEditable || target.closest('.review-panel, textarea, select, input')) return;
            const key = event.key.toLowerCase();
            if (key !== 'j' && key !== 'k') return;
            event.preventDefault();
            move(key === 'j' ? -1 : 1);
        });
    }

    if (!form) return;
    const draft = document.querySelector('#review-draft');
    const policies = [...form.querySelectorAll('.decision-review')];
    const aggregateControls = [...form.querySelectorAll('[data-review-control]')];
    const labels = {a: 'pass', s: 'fail', d: 'unknown', j: 'pass', k: 'fail', l: 'unknown'};
    const directions = {q: 'prev', e: 'next', u: 'prev', o: 'next'};
    let submitting = false;
    let activePolicy = null;

    const normalize = value => value.replace(/\r\n?/g, '\n');
    const dirty = () => policies.some(policy => (policy.querySelector('[data-policy-label]:checked')?.value || '') !== policy.dataset.savedLabel
        || normalize(policy.querySelector('[data-policy-note]').value) !== normalize(policy.dataset.savedNote))
        || aggregateControls.some(control => control.type === 'checkbox'
            ? control.checked !== (control.dataset.savedChecked === '1')
            : control.value !== control.dataset.savedValue);
    const updateDraft = () => { draft.textContent = dirty() ? 'Unsaved changes' : ''; };
    form.addEventListener('input', updateDraft);
    form.addEventListener('change', updateDraft);
    const activatePolicy = event => {
        activePolicy = event.target.closest('.decision-review');
        policies.forEach(policy => policy.classList.toggle('is-active', policy === activePolicy));
    };
    document.addEventListener('focusin', activatePolicy);
    document.addEventListener('click', activatePolicy);
    updateDraft();
    window.addEventListener('beforeunload', event => {
        if (!submitting && dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    form.addEventListener('submit', event => {
        if (submitting) event.preventDefault();
        else submitting = true;
    });
    window.addEventListener('pageshow', () => { submitting = false; updateDraft(); });

    document.addEventListener('keydown', event => {
        if (!desktop.matches || submitting || event.defaultPrevented || event.repeat || event.isComposing) return;
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey) {
            event.preventDefault();
            form.requestSubmit();
            return;
        }
        if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
        const target = event.target;
        if (target.isContentEditable || target.closest('textarea, select, input:not([type="radio"])')) return;

        const key = event.key.toLowerCase();
        if (Object.hasOwn(labels, key)) {
            if (!activePolicy) return;
            event.preventDefault();
            const radio = activePolicy.querySelector(`[data-policy-label][value="${labels[key]}"]`);
            radio.focus();
            radio.click();
        } else if (Object.hasOwn(directions, key)) {
            event.preventDefault();
            document.querySelector(`.case-navigation a[rel="${directions[key]}"]`)?.click();
        }
    });
})();
