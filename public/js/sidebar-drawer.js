(() => {
    const MOBILE_MEDIA_QUERY = '(max-width: 1023px)';
    const DESKTOP_OPEN_STORAGE_KEY = 'pm_sidebar_desktop_open';
    const DRAWER_LOCK_CLASS = 'pm-drawer-open';

    const mediaQuery = window.matchMedia(MOBILE_MEDIA_QUERY);
    let lastTriggerEl = null;
    let isInitialized = false;

    const getSidebarEl = () =>
        document.getElementById('pm-sidebar-drawer') ||
        document.querySelector('.fi-main-sidebar');

    const getOpenTriggerEl = () =>
        document.querySelector('[data-sidebar-open-btn]') ||
        document.querySelector('.fi-topbar-open-sidebar-btn');

    const readDesktopPref = (fallbackValue) => {
        try {
            const raw = window.localStorage.getItem(DESKTOP_OPEN_STORAGE_KEY);
            if (raw === 'true') return true;
            if (raw === 'false') return false;
        } catch {
            // Ignore storage access errors in restricted contexts.
        }

        return Boolean(fallbackValue);
    };

    const writeDesktopPref = (isOpen) => {
        try {
            window.localStorage.setItem(DESKTOP_OPEN_STORAGE_KEY, JSON.stringify(Boolean(isOpen)));
        } catch {
            // Ignore storage access errors in restricted contexts.
        }
    };

    const setScrollLock = (locked) => {
        const root = document.documentElement;
        const body = document.body;

        if (locked) {
            root.classList.add(DRAWER_LOCK_CLASS);
            body?.classList.add(DRAWER_LOCK_CLASS);
        } else {
            root.classList.remove(DRAWER_LOCK_CLASS);
            body?.classList.remove(DRAWER_LOCK_CLASS);
        }
    };

    const syncSidebarInert = (store) => {
        const sidebarEl = getSidebarEl();
        if (!sidebarEl) return;

        if (store.isMobile && !store.isOpen) {
            sidebarEl.setAttribute('inert', '');
        } else {
            sidebarEl.removeAttribute('inert');
        }
    };

    const getFocusableInsideSidebar = (sidebarEl) => {
        if (!sidebarEl) return [];

        return Array.from(
            sidebarEl.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
            ),
        ).filter((el) => {
            if (el.closest('[style*="display: none"]')) return false;
            return el.getClientRects().length > 0;
        });
    };

    const scrollActiveItemIntoView = (sidebarEl) => {
        const nav = sidebarEl?.querySelector('.fi-sidebar-nav');
        if (!nav) return;

        const activeItem =
            sidebarEl.querySelector('.fi-sidebar-item.fi-active') ||
            sidebarEl.querySelector('.fi-sidebar-group.fi-active');

        if (!activeItem) return;

        const navRect = nav.getBoundingClientRect();
        const itemRect = activeItem.getBoundingClientRect();

        if (itemRect.top < navRect.top || itemRect.bottom > navRect.bottom) {
            activeItem.scrollIntoView({ block: 'center', behavior: 'instant' });
        }
    };

    const enhanceSidebarStore = () => {
        if (isInitialized || !window.Alpine) return;

        const store = window.Alpine.store('sidebar');
        if (!store) return;

        isInitialized = true;

        const mobile = mediaQuery.matches;
        const desktopPref = readDesktopPref(store.isOpen);

        store.isMobile = mobile;
        store.desktopOpen = desktopPref;

        if (mobile) {
            store.isOpen = false;
            setScrollLock(false);
        } else {
            store.isOpen = desktopPref;
            writeDesktopPref(desktopPref);
        }

        store.open = function () {
            if (this.isMobile) {
                lastTriggerEl =
                    document.activeElement instanceof HTMLElement &&
                    document.activeElement !== document.body
                        ? document.activeElement
                        : getOpenTriggerEl();

                this.isOpen = true;
                setScrollLock(true);

                const sidebarEl = getSidebarEl();
                sidebarEl?.removeAttribute('inert');

                window.requestAnimationFrame(() => {
                    window.requestAnimationFrame(() => {
                        const drawer = getSidebarEl();
                        scrollActiveItemIntoView(drawer);

                        const closeBtn = drawer?.querySelector('[data-sidebar-close-btn]');
                        if (closeBtn instanceof HTMLElement) {
                            closeBtn.focus({ preventScroll: true });
                            return;
                        }

                        const focusables = getFocusableInsideSidebar(drawer);
                        focusables[0]?.focus({ preventScroll: true });
                    });
                });

                return;
            }

            this.isOpen = true;
            this.desktopOpen = true;
            writeDesktopPref(true);
            syncSidebarInert(this);
        };

        store.close = function (returnFocus = true) {
            const shouldReturnFocus = returnFocus !== false;

            if (this.isMobile) {
                const wasOpen = Boolean(this.isOpen);
                this.isOpen = false;
                setScrollLock(false);
                syncSidebarInert(this);

                if (wasOpen && shouldReturnFocus) {
                    window.requestAnimationFrame(() => {
                        const target =
                            lastTriggerEl &&
                            document.contains(lastTriggerEl) &&
                            lastTriggerEl.getClientRects().length > 0
                                ? lastTriggerEl
                                : getOpenTriggerEl();

                        if (target instanceof HTMLElement) {
                            target.focus({ preventScroll: true });
                        }
                        lastTriggerEl = null;
                    });
                }

                return;
            }

            this.isOpen = false;
            this.desktopOpen = false;
            writeDesktopPref(false);
            syncSidebarInert(this);
        };

        store.toggle = function () {
            if (this.isOpen) {
                this.close(true);
            } else {
                this.open();
            }
        };

        window.Alpine.effect(() => {
            // Keep inert attribute synchronized whenever store state mutates directly.
            const _isOpen = store.isOpen;
            const _isMobile = store.isMobile;
            void _isOpen;
            void _isMobile;

            if (!store.isMobile) {
                setScrollLock(false);
            }

            window.requestAnimationFrame(() => syncSidebarInert(store));
        });

        const handleViewportChange = (event) => {
            const nextIsMobile = Boolean(event.matches);
            const wasMobile = Boolean(store.isMobile);

            if (nextIsMobile === wasMobile) {
                return;
            }

            if (nextIsMobile) {
                store.desktopOpen = Boolean(store.isOpen);
                writeDesktopPref(store.desktopOpen);
                store.isMobile = true;
                store.isOpen = false;
                setScrollLock(false);
            } else {
                setScrollLock(false);
                store.isMobile = false;
                store.isOpen = readDesktopPref(store.desktopOpen);
            }

            syncSidebarInert(store);
        };

        if (typeof mediaQuery.addEventListener === 'function') {
            mediaQuery.addEventListener('change', handleViewportChange);
        } else if (typeof mediaQuery.addListener === 'function') {
            mediaQuery.addListener(handleViewportChange);
        }

        document.addEventListener('keydown', (event) => {
            if (!store.isMobile || !store.isOpen) {
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                store.close(true);
                return;
            }

            if (event.key === 'Tab') {
                const sidebarEl = getSidebarEl();
                const focusables = getFocusableInsideSidebar(sidebarEl);
                if (focusables.length === 0) {
                    event.preventDefault();
                    return;
                }

                const first = focusables[0];
                const last = focusables[focusables.length - 1];

                if (event.shiftKey) {
                    if (document.activeElement === first || !sidebarEl?.contains(document.activeElement)) {
                        event.preventDefault();
                        last.focus();
                    }
                } else if (document.activeElement === last || !sidebarEl?.contains(document.activeElement)) {
                    event.preventDefault();
                    first.focus();
                }
            }
        });

        document.addEventListener('livewire:navigated', () => {
            setScrollLock(false);
            if (store.isMobile) {
                store.close(false);
            }
        });

        document.addEventListener('DOMContentLoaded', () => {
            syncSidebarInert(store);
        });
    };

    document.addEventListener('alpine:init', enhanceSidebarStore);

    if (window.Alpine?.store?.('sidebar')) {
        enhanceSidebarStore();
    }
})();
