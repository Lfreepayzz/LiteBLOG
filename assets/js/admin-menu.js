(() => {
    const button = document.querySelector('.admin-menu-toggle');
    const menu = document.getElementById('admin-menu');
    const backdrop = document.querySelector('.admin-menu-backdrop');
    const workspace = document.getElementById('admin-main');
    if (!button || !menu || !backdrop || !workspace) return;

    const mobile = window.matchMedia('(max-width: 760px)');
    const setExpanded = (expanded) => {
        const drawerOpen = mobile.matches && expanded;
        if (!expanded && menu.contains(document.activeElement)) button.focus({ preventScroll: true });
        backdrop.hidden = !drawerOpen;
        workspace.inert = drawerOpen;
        menu.hidden = !expanded;
        button.setAttribute('aria-expanded', String(expanded));
        button.setAttribute('aria-label', expanded ? '收起管理菜单' : '展开管理菜单');
        if (drawerOpen) menu.focus({ preventScroll: true });
    };

    button.hidden = false;
    setExpanded(!mobile.matches);
    mobile.addEventListener('change', () => setExpanded(!mobile.matches));
    button.addEventListener('click', () => setExpanded(menu.hidden));
    backdrop.addEventListener('click', () => setExpanded(false));
    document.addEventListener('keydown', (event) => {
        if (!event.defaultPrevented && event.key === 'Escape' && !backdrop.hidden) {
            event.preventDefault();
            setExpanded(false);
        }
    });

    // Grouped menus start collapsed; the active group stays open.
    menu.querySelectorAll('.admin-submenu').forEach((submenu) => {
        const link = submenu.previousElementSibling;
        if (!link || !link.classList.contains('admin-link')) return;
        const wrapper = document.createElement('div');
        wrapper.className = 'admin-menu-group';
        link.before(wrapper);
        wrapper.append(link, submenu);
        if (!submenu.id) submenu.id = 'admin-submenu-' + Math.random().toString(36).slice(2, 8);
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'admin-submenu-toggle';
        toggle.setAttribute('aria-controls', submenu.id);
        toggle.innerHTML = '<span aria-hidden="true">\u25be</span>';
        link.after(toggle);
        const setOpen = (open) => {
            submenu.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
            toggle.setAttribute('aria-label', open ? '收起子菜单' : '展开子菜单');
        };
        setOpen(link.classList.contains('active') || submenu.querySelector('[aria-current="page"]') !== null);
        toggle.addEventListener('click', () => setOpen(submenu.hidden));
    });
})();
