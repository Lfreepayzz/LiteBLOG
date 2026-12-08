(() => {
    const select = document.querySelector('[data-driver-select]');
    if (!select) return;
    const groups = document.querySelectorAll('[data-driver-fields]');
    const sync = () => {
        for (const group of groups) group.hidden = group.dataset.driverFields !== select.value;
    };
    select.addEventListener('change', sync);
    sync();
})();
