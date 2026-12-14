const DAY_SELECTOR = '[data-team-date-day]';

function focusables(grid) {
    return Array.from(grid.querySelectorAll('a' + DAY_SELECTOR)).filter((day) => day.offsetParent !== null || day.getClientRects().length > 0);
}

function move(grid, current, delta) {
    const items = focusables(grid);
    const index = items.indexOf(current);
    if (index === -1) return;
    const next = items[index + delta];
    if (next) next.focus();
}

export default function registerTeamDatePicker(doc = document) {
    const attach = () => {
        if (doc.body?.dataset.teamDatePickerBound === '1') return;
        if (doc.body) doc.body.dataset.teamDatePickerBound = '1';

        doc.addEventListener('click', (event) => {
            const toggle = event.target.closest?.('[data-team-date-toggle]');
            if (!toggle) return;
            const root = toggle.closest('[data-team-date-picker]');
            const grid = root?.querySelector('[data-team-date-grid]');
            if (!grid) return;
            requestAnimationFrame(() => {
                const selected = grid.querySelector('a' + DAY_SELECTOR + '[aria-current="date"]') || focusables(grid)[0];
                selected?.focus();
            });
        });

        doc.addEventListener('keydown', (event) => {
            const grid = event.target.closest?.('[data-team-date-grid]');
            if (!grid) return;
            const current = event.target.closest?.(DAY_SELECTOR);
            if (!current) return;
            if (event.key === 'ArrowRight') {
                event.preventDefault();
                move(grid, current, 1);
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                move(grid, current, -1);
            } else if (event.key === 'ArrowDown') {
                event.preventDefault();
                move(grid, current, 7);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                move(grid, current, -7);
            }
        });
    };

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', attach, { once: true });
        return null;
    }

    attach();

    return null;
}
