function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function extractErrorMessage(payload, fallback) {
    if (payload && payload.errors && typeof payload.errors === 'object') {
        const firstField = Object.keys(payload.errors)[0];
        if (firstField && Array.isArray(payload.errors[firstField]) && payload.errors[firstField][0]) {
            return String(payload.errors[firstField][0]);
        }
    }

    if (payload && typeof payload.message === 'string' && payload.message.trim() !== '') {
        return payload.message;
    }

    return fallback;
}

async function requestJson(url, { method = 'GET', body = null, fallbackError = 'Terjadi kesalahan pada server.' } = {}) {
    const headers = {
        Accept: 'application/json',
    };

    if (method !== 'GET') {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-TOKEN'] = csrfToken();
    }

    const response = await fetch(url, {
        method,
        headers,
        body: body !== null ? JSON.stringify(body) : undefined,
    });

    const data = await response.json().catch(() => null);
    if (!response.ok) {
        return {
            ok: false,
            data,
            error: extractErrorMessage(data, fallbackError),
        };
    }

    return {
        ok: true,
        data: data || {},
        error: '',
    };
}

export function createPosTerminal(config = {}) {
    return {
        products: Array.isArray(config.products) ? config.products : [],
        pendingSales: Array.isArray(config.pendingSales) ? config.pendingSales : [],
        hasOpenShift: Boolean(config.hasOpenShift),
        qrisImageUrl: config.qrisImageUrl || null,
        routes: config.routes || {},

        search: '',
        selectedCategoryId: 'all',
        cart: [],
        preferredMethod: 'cash',
        rightTab: 'cart',
        mobileDrawerOpen: false,

        productsLoading: false,
        productsError: '',
        pendingLoading: false,
        pendingError: '',

        checkoutLoading: false,
        checkoutError: '',

        openShiftModalOpen: !config.hasOpenShift && Boolean(config.autoPromptShift),
        paymentModalOpen: false,
        activePendingSale: null,
        paymentMethod: 'cash',
        amountPaidInput: '',
        referenceNumber: '',
        paymentLoading: false,
        paymentError: '',

        cancelModalOpen: false,
        cancelTargetSale: null,
        cancelReason: '',
        cancelLoading: false,
        cancelError: '',

        successModalOpen: false,
        lastConfirmedPayload: null,
        lastTriggerEl: null,
        printNoticeStatus: '',
        printNoticeMessage: '',
        printConnectChooserOpen: false,
        printActionError: '',
        printBusy: false,

        formatRupiah(amount) {
            const num = Number(amount) || 0;
            const hasDecimals = Math.abs(num - Math.round(num)) > 0.001;

            return 'Rp ' + num.toLocaleString('id-ID', {
                minimumFractionDigits: hasDecimals ? 2 : 0,
                maximumFractionDigits: hasDecimals ? 2 : 0,
            });
        },

        productInitials(product) {
            const source = String(product?.category_name || product?.name || 'PR').trim();
            const words = source.split(/\s+/).filter(Boolean);
            if (words.length >= 2) {
                return (words[0].charAt(0) + words[1].charAt(0)).toUpperCase();
            }

            return source.slice(0, 2).toUpperCase();
        },

        filteredProducts() {
            const term = this.search.trim().toLowerCase();
            const catFilter = this.selectedCategoryId;

            return this.products.filter((product) => {
                if (catFilter !== 'all' && String(product.category_id) !== String(catFilter)) {
                    return false;
                }

                if (term === '') {
                    return true;
                }

                const name = String(product.name || '').toLowerCase();
                const code = String(product.code || '').toLowerCase();

                return name.includes(term) || code.includes(term);
            });
        },

        handleSearchEnter() {
            const term = this.search.trim().toLowerCase();
            if (term === '') {
                return;
            }

            const exactMatch = this.products.find(
                (product) => String(product.code || '').toLowerCase() === term
            );

            if (exactMatch && Number(exactMatch.stock) > 0) {
                this.addToCart(exactMatch);
                this.search = '';
            }
        },

        cartQtyFor(productId) {
            const item = this.cart.find((entry) => entry.product_id === productId);

            return item ? item.quantity : 0;
        },

        cartCount() {
            return this.cart.reduce((sum, item) => sum + item.quantity, 0);
        },

        cartTotal() {
            return Math.round(
                this.cart.reduce((sum, item) => sum + (Number(item.selling_price) * item.quantity), 0) * 100
            ) / 100;
        },

        addToCart(product, triggerEl = null) {
            this.checkoutError = '';

            if (!this.hasOpenShift) {
                this.openShiftModal(triggerEl);
                return;
            }

            const availableStock = Number(product.stock) || 0;
            if (availableStock <= 0) {
                this.checkoutError = `Stok ${product.name} sedang habis.`;
                return;
            }

            const existing = this.cart.find((entry) => entry.product_id === product.id);
            if (existing) {
                if (existing.quantity >= availableStock) {
                    this.checkoutError = `Jumlah ${product.name} di keranjang sudah mencapai stok tersedia (${availableStock} ${product.unit}).`;
                    return;
                }
                existing.quantity += 1;
                existing.stock = availableStock;
                existing.selling_price = Number(product.selling_price);
            } else {
                this.cart.push({
                    product_id: product.id,
                    code: product.code,
                    name: product.name,
                    unit: product.unit,
                    selling_price: Number(product.selling_price),
                    stock: availableStock,
                    quantity: 1,
                });
            }

            this.rightTab = 'cart';
        },

        incrementQty(item) {
            this.checkoutError = '';
            const latest = this.products.find((p) => p.id === item.product_id);
            const maxStock = latest ? Number(latest.stock) : Number(item.stock);

            if (item.quantity >= maxStock) {
                this.checkoutError = `Stok ${item.name} tersedia maksimal ${maxStock} ${item.unit}.`;
                return;
            }

            item.quantity += 1;
            item.stock = maxStock;
        },

        decrementQty(item) {
            this.checkoutError = '';
            if (item.quantity <= 1) {
                this.removeItem(item.product_id);
                return;
            }
            item.quantity -= 1;
        },

        removeItem(productId) {
            this.checkoutError = '';
            this.cart = this.cart.filter((item) => item.product_id !== productId);
        },

        clearCart() {
            this.checkoutError = '';
            this.cart = [];
        },

        async refreshProducts() {
            if (!this.routes.products) {
                return;
            }

            this.productsLoading = true;
            this.productsError = '';

            try {
                const result = await requestJson(this.routes.products, {
                    fallbackError: 'Gagal memuat katalog produk.',
                });

                if (!result.ok) {
                    this.productsError = result.error;
                    return;
                }

                this.products = Array.isArray(result.data.products) ? result.data.products : [];
            } catch {
                this.productsError = 'Koneksi gagal saat memuat katalog produk.';
            } finally {
                this.productsLoading = false;
            }
        },

        async refreshPending() {
            if (!this.routes.pending) {
                return;
            }

            this.pendingLoading = true;
            this.pendingError = '';

            try {
                const result = await requestJson(this.routes.pending, {
                    fallbackError: 'Gagal memuat antrean pending.',
                });

                if (!result.ok) {
                    this.pendingError = result.error;
                    return;
                }

                this.pendingSales = Array.isArray(result.data.pending_sales) ? result.data.pending_sales : [];
            } catch {
                this.pendingError = 'Koneksi gagal saat memuat antrean pending.';
            } finally {
                this.pendingLoading = false;
            }
        },

        async submitCheckout(triggerEl = null) {
            if (!this.hasOpenShift) {
                this.openShiftModal(triggerEl);
                return;
            }

            if (this.cart.length === 0 || this.checkoutLoading) {
                return;
            }

            this.checkoutLoading = true;
            this.checkoutError = '';

            try {
                const result = await requestJson(this.routes.checkout, {
                    method: 'POST',
                    body: {
                        method: this.preferredMethod,
                        items: this.cart.map((item) => ({
                            product_id: item.product_id,
                            quantity: item.quantity,
                        })),
                    },
                    fallbackError: 'Gagal membuat transaksi pending.',
                });

                if (!result.ok) {
                    this.checkoutError = result.error;
                    return;
                }

                const createdSale = result.data.sale;
                if (createdSale) {
                    this.pendingSales = [
                        createdSale,
                        ...this.pendingSales.filter((entry) => entry.id !== createdSale.id),
                    ];
                    this.cart = [];
                    this.mobileDrawerOpen = false;
                    this.openPaymentModal(createdSale, triggerEl);
                }
            } catch {
                this.checkoutError = 'Koneksi ke server gagal saat membuat transaksi pending.';
            } finally {
                this.checkoutLoading = false;
            }
        },

        openShiftModal(triggerEl = null) {
            this.lastTriggerEl = triggerEl || document.activeElement;
            this.openShiftModalOpen = true;
            this.$nextTick(() => {
                if (this.$refs.shiftOpeningCashInput) {
                    this.$refs.shiftOpeningCashInput.focus();
                }
            });
        },

        closeShiftModal() {
            const wasOpen = this.openShiftModalOpen;
            this.openShiftModalOpen = false;
            if (wasOpen && this.lastTriggerEl && typeof this.lastTriggerEl.focus === 'function') {
                this.$nextTick(() => this.lastTriggerEl.focus());
            }
        },

        openPaymentModal(sale, triggerEl = null) {
            this.lastTriggerEl = triggerEl || document.activeElement;
            this.activePendingSale = sale;
            this.paymentMethod = sale?.payment?.method === 'qris' ? 'qris' : 'cash';
            this.amountPaidInput = '';
            this.referenceNumber = '';
            this.paymentError = '';
            this.paymentModalOpen = true;

            this.$nextTick(() => {
                if (this.paymentMethod === 'cash' && this.$refs.cashTenderedInput) {
                    this.$refs.cashTenderedInput.focus();
                } else if (this.$refs.confirmPaymentBtn) {
                    this.$refs.confirmPaymentBtn.focus();
                }
            });
        },

        closePaymentModal() {
            const wasOpen = this.paymentModalOpen;
            this.paymentModalOpen = false;
            this.paymentError = '';
            if (wasOpen && this.lastTriggerEl && typeof this.lastTriggerEl.focus === 'function') {
                this.$nextTick(() => this.lastTriggerEl.focus());
            }
        },

        holdPendingAndClose() {
            this.closePaymentModal();
            this.rightTab = 'pending';
        },

        parsedAmountPaid() {
            if (this.amountPaidInput === '' || this.amountPaidInput === null || this.amountPaidInput === undefined) {
                return null;
            }
            const val = Number(this.amountPaidInput);

            return Number.isFinite(val) && val >= 0 ? val : null;
        },

        isCashInsufficient() {
            if (this.paymentMethod !== 'cash' || !this.activePendingSale) {
                return false;
            }
            const paid = this.parsedAmountPaid();
            if (paid === null) {
                return true;
            }

            return paid < Number(this.activePendingSale.total_amount);
        },

        cashChangeAmount() {
            if (!this.activePendingSale) {
                return 0;
            }
            const paid = this.parsedAmountPaid();
            if (paid === null) {
                return 0;
            }

            return Math.round((paid - Number(this.activePendingSale.total_amount)) * 100) / 100;
        },

        setExactCash() {
            if (!this.activePendingSale) {
                return;
            }
            const total = Math.round(Number(this.activePendingSale.total_amount) * 100) / 100;
            this.amountPaidInput = Number.isInteger(total) ? String(total) : total.toFixed(2);
        },

        setQuickCash(amount) {
            this.amountPaidInput = String(amount);
        },

        confirmPaymentUrl(saleId) {
            return String(this.routes.confirmTemplate || '/pos/sales/__ID__/confirm-payment').replace('__ID__', String(saleId));
        },

        cancelPendingUrl(saleId) {
            return String(this.routes.cancelPendingTemplate || '/pos/sales/__ID__/cancel-pending').replace('__ID__', String(saleId));
        },

        async confirmPayment() {
            if (!this.activePendingSale || this.paymentLoading) {
                return;
            }

            if (this.paymentMethod === 'cash' && this.isCashInsufficient()) {
                this.paymentError = 'Nominal uang tunai belum mencukupi total tagihan.';
                return;
            }

            this.paymentLoading = true;
            this.paymentError = '';

            try {
                const result = await requestJson(this.confirmPaymentUrl(this.activePendingSale.id), {
                    method: 'POST',
                    body: {
                        method: this.paymentMethod,
                        amount_paid: this.paymentMethod === 'cash' ? this.parsedAmountPaid() : null,
                        reference_number: this.paymentMethod === 'qris' ? (this.referenceNumber.trim() || null) : null,
                    },
                    fallbackError: 'Gagal mengonfirmasi pembayaran.',
                });

                if (!result.ok) {
                    this.paymentError = result.error;
                    this.refreshProducts();
                    return;
                }

                const data = result.data;
                this.pendingSales = this.pendingSales.filter((entry) => entry.id !== this.activePendingSale.id);
                this.paymentModalOpen = false;
                this.activePendingSale = null;
                this.lastConfirmedPayload = data;
                this.printNoticeStatus = '';
                this.printNoticeMessage = '';
                this.printConnectChooserOpen = false;
                this.printActionError = '';
                this.successModalOpen = true;

                this.refreshProducts();

                window.dispatchEvent(new CustomEvent('kamart:payment-confirmed', { detail: data }));

                if (data.auto_print_receipt) {
                    this.runAutoPrint(data);
                }

                this.$nextTick(() => {
                    if (this.$refs.successDoneBtn) {
                        this.$refs.successDoneBtn.focus();
                    }
                });
            } catch {
                this.paymentError = 'Koneksi ke server gagal saat mengonfirmasi pembayaran.';
            } finally {
                this.paymentLoading = false;
            }
        },

        openCancelModal(sale, triggerEl = null) {
            this.lastTriggerEl = triggerEl || document.activeElement;
            this.cancelTargetSale = sale;
            this.cancelReason = '';
            this.cancelError = '';
            this.paymentModalOpen = false;
            this.cancelModalOpen = true;

            this.$nextTick(() => {
                if (this.$refs.cancelReasonInput) {
                    this.$refs.cancelReasonInput.focus();
                }
            });
        },

        closeCancelModal() {
            const wasOpen = this.cancelModalOpen;
            this.cancelModalOpen = false;
            this.cancelError = '';
            if (wasOpen && this.lastTriggerEl && typeof this.lastTriggerEl.focus === 'function') {
                this.$nextTick(() => this.lastTriggerEl.focus());
            }
        },

        async submitCancelPending() {
            if (!this.cancelTargetSale || this.cancelLoading) {
                return;
            }

            const trimmedReason = this.cancelReason.trim();
            if (trimmedReason === '') {
                this.cancelError = 'Alasan pembatalan wajib diisi.';
                return;
            }

            this.cancelLoading = true;
            this.cancelError = '';

            try {
                const result = await requestJson(this.cancelPendingUrl(this.cancelTargetSale.id), {
                    method: 'POST',
                    body: {
                        reason: trimmedReason,
                    },
                    fallbackError: 'Gagal membatalkan transaksi pending.',
                });

                if (!result.ok) {
                    this.cancelError = result.error;
                    return;
                }

                this.pendingSales = this.pendingSales.filter((entry) => entry.id !== this.cancelTargetSale.id);
                this.cancelModalOpen = false;
                this.cancelTargetSale = null;
                this.activePendingSale = null;
            } catch {
                this.cancelError = 'Koneksi ke server gagal saat membatalkan transaksi.';
            } finally {
                this.cancelLoading = false;
            }
        },

        closeSuccessModal() {
            this.successModalOpen = false;
            this.lastConfirmedPayload = null;
            this.printNoticeStatus = '';
            this.printNoticeMessage = '';
            this.printConnectChooserOpen = false;
            this.printActionError = '';
            if (this.$refs.posSearchInput) {
                this.$nextTick(() => this.$refs.posSearchInput.focus());
            }
        },

        async runAutoPrint(payload) {
            if (!window.KamartPrinter || typeof window.KamartPrinter.printReceipt !== 'function') {
                this.printNoticeStatus = 'unconnected';
                this.printNoticeMessage = 'Pembayaran berhasil, namun printer thermal belum terhubung.';
                return;
            }

            this.printNoticeStatus = 'printing';
            this.printNoticeMessage = 'Mengirim struk ke printer...';
            try {
                const res = await window.KamartPrinter.printReceipt(payload);
                if (res && res.printed) {
                    this.printNoticeStatus = 'printed';
                    this.printNoticeMessage = `Struk dikirim ke printer (mode ${res.mode}).`;
                    this.printConnectChooserOpen = false;
                } else {
                    this.printNoticeStatus = 'unconnected';
                    this.printNoticeMessage = 'Pembayaran berhasil, namun printer thermal belum terhubung.';
                }
            } catch (error) {
                this.printNoticeStatus = 'unconnected';
                this.printNoticeMessage = error?.message || 'Pembayaran berhasil, namun printer thermal belum terhubung.';
            }
        },

        async triggerManualPrint() {
            if (!this.lastConfirmedPayload || this.printBusy) {
                return;
            }

            this.printActionError = '';
            if (window.KamartPrinter && typeof window.KamartPrinter.printReceipt === 'function') {
                this.printBusy = true;
                try {
                    const res = await window.KamartPrinter.printReceipt(this.lastConfirmedPayload);
                    if (res && res.printed) {
                        this.printNoticeStatus = 'printed';
                        this.printNoticeMessage = `Struk dikirim ke printer (mode ${res.mode}).`;
                        this.printConnectChooserOpen = false;
                    } else {
                        this.printNoticeStatus = 'unconnected';
                        this.printNoticeMessage = res?.reason || 'Printer thermal belum terhubung.';
                    }
                } catch (error) {
                    this.printNoticeStatus = 'unconnected';
                    this.printNoticeMessage = error?.message || 'Printer thermal belum terhubung.';
                } finally {
                    this.printBusy = false;
                }
                return;
            }

            this.printViaSystemDialog();
        },

        printViaSystemDialog() {
            if (!this.lastConfirmedPayload) {
                return;
            }
            const printUrl = this.lastConfirmedPayload.print_url || this.lastConfirmedPayload.receipt_url;
            if (window.KamartPrinter && typeof window.KamartPrinter.printViaSystemDialog === 'function' && this.lastConfirmedPayload.print_url) {
                window.KamartPrinter.printViaSystemDialog(this.lastConfirmedPayload.print_url);
                this.printNoticeStatus = 'printed';
                this.printNoticeMessage = 'Dialog cetak sistem operasi dibuka.';
                return;
            }
            if (printUrl) {
                window.open(printUrl, '_blank', 'noopener');
            }
        },

        async connectAndPrint(transport) {
            if (!window.KamartPrinter || this.printBusy) {
                return;
            }
            this.printBusy = true;
            this.printActionError = '';
            try {
                if (transport === 'usb') {
                    await window.KamartPrinter.connectWebUsb();
                } else if (transport === 'serial') {
                    await window.KamartPrinter.connectWebSerial();
                } else if (transport === 'bluetooth') {
                    await window.KamartPrinter.connectWebBluetooth();
                } else if (transport === 'rawbt') {
                    window.KamartPrinter.setMode('rawbt');
                }

                if (this.lastConfirmedPayload) {
                    await this.runAutoPrint(this.lastConfirmedPayload);
                }
            } catch (error) {
                this.printActionError = error?.message || 'Gagal menghubungkan printer.';
            } finally {
                this.printBusy = false;
            }
        },

        handleEscape() {
            if (this.cancelModalOpen) {
                this.closeCancelModal();
                return;
            }
            if (this.successModalOpen) {
                this.closeSuccessModal();
                return;
            }
            if (this.paymentModalOpen) {
                this.closePaymentModal();
                return;
            }
            if (this.openShiftModalOpen) {
                this.closeShiftModal();
                return;
            }
            if (this.mobileDrawerOpen) {
                this.mobileDrawerOpen = false;
            }
        },
    };
}
