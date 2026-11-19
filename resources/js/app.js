import './bootstrap';
import Alpine from 'alpinejs';
import Chart from 'chart.js/auto';
import { initPwa } from './pwa';
import { createPosTerminal } from './pos-terminal';
import { createKamartPrinter } from './thermal-printer';

window.Alpine = Alpine;
window.Chart = Chart;
window.kamartPosTerminal = createPosTerminal;
window.KamartPrinter = createKamartPrinter();

window.kamartShell = function kamartShell() {
    let savedCollapsed = false;
    try {
        savedCollapsed = window.localStorage.getItem('kamart.sidebarCollapsed') === 'true';
    } catch {
        savedCollapsed = false;
    }

    return {
        sidebarCollapsed: savedCollapsed,
        mobileMenuOpen: false,
        userMenuOpen: false,

        toggleSidebar() {
            this.sidebarCollapsed = !this.sidebarCollapsed;
            try {
                window.localStorage.setItem('kamart.sidebarCollapsed', String(this.sidebarCollapsed));
            } catch {
                // Ignore storage errors in private contexts
            }
        },

        openMobileMenu() {
            this.mobileMenuOpen = true;
            this.$nextTick(() => {
                if (this.$refs.mobileCloseButton) {
                    this.$refs.mobileCloseButton.focus();
                }
            });
        },

        closeMobileMenu() {
            const wasOpen = this.mobileMenuOpen;
            this.mobileMenuOpen = false;
            if (wasOpen && this.$refs.mobileOpenButton) {
                this.$nextTick(() => this.$refs.mobileOpenButton.focus());
            }
        },
    };
};

initPwa();
Alpine.start();
