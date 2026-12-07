(function () {
    const form = document.getElementById('permissionEditorForm');
    if (!form) return;
    const search = document.getElementById('permissionSearch');
    const changes = document.getElementById('permissionChanges');
    const empty = document.getElementById('permissionNoResults');
    const modules = Array.from(form.querySelectorAll('[data-permission-module]'), function (module) {
        const toggle = module.querySelector('[data-module-switch]');
        const rows = Array.from(module.querySelectorAll('[data-permission-row]'), function (row) {
            return {row, terms: row.dataset.search.toLowerCase()};
        });
        return {
            module, toggle, rows, initial: toggle.checked,
            details: module.querySelector('[data-module-details]'),
            controls: module.querySelector('[data-module-controls]')
        };
    });

    const sectionSwitches = Array.from(form.querySelectorAll('[data-section-switch]'), function (toggle) {
        const offValue = toggle.previousElementSibling;
        toggle.indeterminate = offValue.value === 'mixed';
        const initial = toggle.checked ? toggle.value : offValue.value;
        toggle.addEventListener('change', function () {
            offValue.value = 'deny';
        });
        return {toggle, offValue, initial};
    });

    function filterSections() {
        const terms = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        let visible = false;
        for (const group of modules) {
            for (const item of group.rows) {
                item.row.hidden = !terms.every(term => item.terms.includes(term));
            }
            group.module.hidden = group.rows.every(item => item.row.hidden);
            if (terms.length && !group.module.hidden && group.toggle.checked) group.details.open = true;
            if (!group.module.hidden) visible = true;
        }
        empty.hidden = visible;
    }

    function updateChanges() {
        let pending = modules.filter(group => group.toggle.checked !== group.initial).length;
        for (const {toggle, offValue, initial} of sectionSwitches) {
            const value = toggle.checked ? toggle.value : offValue.value;
            if (value !== initial) pending++;
        }
        changes.textContent = pending ? pending + ' unsaved change' + (pending === 1 ? '' : 's') : '';
    }

    search.addEventListener('input', filterSections);
    form.addEventListener('change', updateChanges);
    for (const group of modules) {
        group.toggle.addEventListener('change', function () {
            group.controls.hidden = !group.toggle.checked;
            group.details.open = group.toggle.checked;
        });
    }
    form.addEventListener('submit', function (event) {
        if (event.target !== form) return;
        form.querySelector('button[type="submit"]').disabled = true;
    });
}());
