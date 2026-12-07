(function () {
    const form = document.getElementById('permissionEditorForm');
    if (!form) return;
    const search = document.getElementById('permissionSearch');
    const filter = document.getElementById('permissionFilter');
    const changes = document.getElementById('permissionChanges');
    const empty = document.getElementById('permissionNoResults');
    const rows = Array.from(form.querySelectorAll('[data-permission-row]'), function (row) {
        const select = row.querySelector('select');
        return {row, select, initial: select.value, terms: row.dataset.search.toLowerCase()};
    });
    const modules = form.querySelectorAll('[data-permission-module]');

    function refresh() {
        const terms = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        let pending = 0;
        let visible = 0;
        for (const item of rows) {
            const value = item.select.value;
            const effective = value === 'inherit' ? item.select.dataset.inherited : value;
            item.select.dataset.effective = effective;
            if (value !== item.initial) pending++;
            const matchesFilter = filter.value === 'all'
                || (filter.value === 'overrides' && value !== 'inherit')
                || (filter.value === 'allowed' && effective === 'allow')
                || (filter.value === 'denied' && effective === 'deny');
            item.row.hidden = !matchesFilter || !terms.every(term => item.terms.includes(term));
            if (!item.row.hidden) visible++;
        }
        form.querySelectorAll('[data-permission-page], [data-permission-section]').forEach(function (group) {
            group.hidden = !group.querySelector('[data-permission-row]:not([hidden])');
        });
        modules.forEach(function (module) {
            const count = module.querySelectorAll('[data-permission-row]:not([hidden])').length;
            module.hidden = count === 0;
            module.querySelector('[data-module-count]').textContent = count + ' controls';
        });
        empty.hidden = visible !== 0;
        changes.textContent = pending ? pending + ' unsaved change' + (pending === 1 ? '' : 's') : '';
    }

    search.addEventListener('input', function () {
        if (search.value.trim()) modules.forEach(module => { module.open = true; });
        refresh();
    });
    filter.addEventListener('change', function () {
        if (filter.value !== 'all') modules.forEach(module => { module.open = true; });
        refresh();
    });
    form.addEventListener('change', refresh);
    form.addEventListener('submit', function (event) {
        if (event.target !== form) return;
        form.querySelector('button[type="submit"]').disabled = true;
    });
    refresh();
}());
