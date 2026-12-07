(function () {
    const form = document.getElementById('permissionEditorForm');
    if (!form) return;
    const search = document.getElementById('permissionSearch');
    const filter = document.getElementById('permissionFilter');
    const changes = document.getElementById('permissionChanges');
    const empty = document.getElementById('permissionNoResults');
    const modules = Array.from(form.querySelectorAll('[data-permission-module]'), function (module) {
        const toggle = module.querySelector('[data-module-switch]');
        const rows = Array.from(module.querySelectorAll('[data-permission-row]'), function (row) {
            const select = row.querySelector('select');
            return {row, select, initial: select.value, terms: row.dataset.search.toLowerCase()};
        });
        return {
            module, toggle, rows, initial: toggle.checked,
            details: module.querySelector('[data-module-details]'),
            controls: module.querySelector('[data-module-controls]'),
            count: module.querySelector('[data-module-count]')
        };
    });

    function refresh() {
        const terms = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        let pending = 0;
        let visible = 0;
        for (const group of modules) {
            const enabled = group.toggle.checked;
            group.controls.hidden = !enabled;
            if (enabled !== group.initial) pending++;
            let count = 0;
            let matchesSearch = false;
            for (const item of group.rows) {
                const value = item.select.value;
                const effective = !enabled ? 'deny' : (value === 'inherit' ? item.select.dataset.inherited : value);
                item.select.dataset.effective = effective;
                if (value !== item.initial) pending++;
                const matchesTerms = terms.every(term => item.terms.includes(term));
                matchesSearch ||= matchesTerms;
                const matchesFilter = filter.value === 'all'
                    || (filter.value === 'overrides' && (!enabled || value !== 'inherit'))
                    || (filter.value === 'allowed' && effective === 'allow')
                    || (filter.value === 'denied' && effective === 'deny');
                item.row.hidden = !matchesFilter || !matchesTerms;
                if (!item.row.hidden) count++;
            }
            group.controls.querySelectorAll('[data-permission-page], [data-permission-section]').forEach(function (section) {
                section.hidden = !section.querySelector('[data-permission-row]:not([hidden])');
            });
            group.module.hidden = count === 0 && (enabled || !matchesSearch);
            group.count.textContent = (enabled ? count : group.rows.length) + ' controls';
            if (!group.module.hidden) visible++;
        }
        empty.hidden = visible !== 0;
        changes.textContent = pending ? pending + ' unsaved change' + (pending === 1 ? '' : 's') : '';
    }

    search.addEventListener('input', function () {
        if (search.value.trim()) modules.forEach(group => { group.details.open = group.toggle.checked; });
        refresh();
    });
    filter.addEventListener('change', function () {
        if (filter.value !== 'all') modules.forEach(group => { group.details.open = group.toggle.checked; });
        refresh();
    });
    form.addEventListener('change', refresh);
    for (const group of modules) {
        group.toggle.addEventListener('change', function () {
            if (group.toggle.checked && filter.value === 'allowed') filter.value = 'all';
            group.details.open = group.toggle.checked;
        });
    }
    form.addEventListener('submit', function (event) {
        if (event.target !== form) return;
        form.querySelector('button[type="submit"]').disabled = true;
    });
    refresh();
}());
