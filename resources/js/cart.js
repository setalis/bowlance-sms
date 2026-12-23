// Глобальное управление корзиной
import {
    buildDeliveryBadge,
    buildDeliveryFeeBadge,
    buildDeliveryHint,
    buildDeliveryFeeHint,
    buildDeliveryMethodSummary,
    buildPickupBadge,
    buildPickupHint,
    buildPickupMethodSummary,
    buildDineInMethodSummary,
    buildSummaryChips,
    calculateDeliveryFee,
    calculateSubtotalFromItems,
    calculateTotalForType,
    roundMoney,
    getDiscountAmountForType,
    getDiscountConfig,
    getDiscountLabels,
    getFooterDeliveryFeeBeforeSelection,
    getFooterDiscountAmountBeforeSelection,
    getFooterTotalBeforeSelection,
} from './discounts.js';

function resetDeliveryFields(data) {
    return {
        ...data,
        deliveryCity: '', deliveryStreet: '', deliveryHouse: '',
        entrance: '', floor: '', apartment: '', intercom: '',
        courierComment: '', receiverPhone: '', leaveAtDoor: false,
        paymentMethod: 'cash',
    };
}

export function initCart() {
    return {
        items: [],
        isOpen: false,
        pricingVersion: 0,

        restoreCheckoutForm(defaults, draft, mode, slots) {
            const savedAt = Number(draft?.savedAt);
            const age = Date.now() - savedAt;
            if (!draft?.formData || !Number.isFinite(age) || age < 0 || age > 60 * 60 * 1000) {
                return null;
            }

            let formData = { ...defaults, ...draft.formData };
            const onsite = mode === 'onsite';
            const modeChanged = draft.orderMode !== mode
                || (onsite ? !['pickup', 'dine_in'].includes(formData.deliveryType) : formData.deliveryType !== 'delivery');

            if (onsite || modeChanged) {
                formData = resetDeliveryFields(formData);
                formData.deliveryType = onsite
                    ? (modeChanged ? 'dine_in' : formData.deliveryType)
                    : 'delivery';
            }

            const invalidTime = formData.deliveryTimeMode === 'scheduled' && !slots.includes(formData.scheduledTime);
            if (invalidTime) {
                formData.scheduledTime = slots[0] || defaults.scheduledTime;
            }
            const step = Number(draft.step);
            return {
                formData,
                step: !onsite && !modeChanged && !invalidTime && [1, 2, 3].includes(step) ? step : 1,
            };
        },

        touchPricing() {
            this.pricingVersion++;
        },

        async init() {
            const savedCart = localStorage.getItem('bowlance_cart');
            if (savedCart) {
                try {
                    this.items = JSON.parse(savedCart);
                } catch (e) {
                    this.items = [];
                }
            }

            if (!window.orderMode || this.items.length === 0) {
                return;
            }

            const previousTotal = roundMoney(this.items.reduce(
                (sum, item) => sum + (parseFloat(item.price) || 0) * (item.quantity || 1),
                0
            ));

            this.applyModePrices();

            if (this.items.some((item) => this.needsServerPrice(item))) {
                await this.repriceFromServer();
            }

            this.saveCart();
            this.touchPricing();

            const nextTotal = roundMoney(this.items.reduce(
                (sum, item) => sum + (parseFloat(item.price) || 0) * (item.quantity || 1),
                0
            ));

            if (previousTotal !== nextTotal) {
                this.showNotification(window.orderModePricing?.updatedMessage || 'Цены обновлены', 'info');
            }
        },

        needsServerPrice(item) {
            if (item.type === 'bowl' || item.type === 'breakfast') {
                return (item.products || []).some((product) => product?.id && product.catalogPrice == null);
            }

            return item.catalogPrice == null;
        },

        modeUnit(catalogPrice) {
            const price = parseFloat(catalogPrice) || 0;

            if (window.orderMode === 'onsite' && window.pricesIncludePickupDiscount && window.orderModePricing?.pickupPercent) {
                return roundMoney(price * (1 - (window.orderModePricing.pickupPercent / 100)));
            }

            return roundMoney(price);
        },

        applyModePrices() {
            this.items.forEach((item) => {
                if (item.type === 'dish') {
                    const addons = (item.addons || []).map((addon) => {
                        const catalogPrice = addon.catalogPrice ?? addon.price;

                        return {
                            ...addon,
                            catalogPrice,
                            price: this.modeUnit(catalogPrice),
                        };
                    });
                    const catalogPrice = item.catalogPrice ?? item.basePrice ?? item.price;
                    const addonsTotal = addons.reduce((sum, addon) => sum + (addon.price * (addon.quantity || 1)), 0);

                    item.catalogPrice = catalogPrice;
                    item.addons = addons;
                    item.basePrice = this.modeUnit(catalogPrice);
                    item.price = roundMoney(item.basePrice + addonsTotal);

                    return;
                }

                if (item.type === 'bowl' || item.type === 'breakfast') {
                    if ((item.products || []).some((product) => product?.catalogPrice != null)) {
                        item.products = item.products.map((product) => ({
                            ...product,
                            price: this.modeUnit(product.catalogPrice ?? product.price),
                            catalogPrice: product.catalogPrice ?? product.price,
                        }));
                        item.price = roundMoney(item.products.reduce(
                            (sum, product) => sum + (parseFloat(product.price) * (product.quantity || 1)),
                            0
                        ));
                        item.catalogPrice = item.price;
                    } else if (item.catalogPrice != null) {
                        item.price = this.modeUnit(item.catalogPrice);
                    }

                    return;
                }

                if (item.catalogPrice != null) {
                    item.price = this.modeUnit(item.catalogPrice);
                }
            });
        },

        async repriceFromServer() {
            const csrfMeta = document.querySelector('meta[name="csrf-token"]');

            if (!csrfMeta) {
                return;
            }

            try {
                const response = await fetch('/cart/reprice', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfMeta.getAttribute('content'),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        items: this.items.map((item) => ({
                            type: item.type,
                            id: item.id,
                            name: item.name,
                            price: item.catalogPrice ?? item.price,
                            quantity: item.quantity,
                            products: item.products || null,
                            addons: item.addons || null,
                        })),
                    }),
                });

                if (!response.ok) {
                    return;
                }

                const result = await response.json();

                this.items = this.items.map((item, index) => {
                    const priced = result.items?.[index];

                    if (!priced) {
                        return item;
                    }

                    return {
                        ...item,
                        price: priced.price,
                        catalogPrice: priced.catalogPrice ?? item.catalogPrice,
                        name: priced.name || item.name,
                        products: priced.products || item.products,
                        addons: priced.addons || item.addons,
                    };
                });
            } catch {
                return;
            }
        },

        isOrdersEnabled() {
            return typeof window !== 'undefined' && window.siteOrdersEnabled === true;
        },

        // Добавить блюдо в корзину
        addDish(dish) {
            if (!this.isOrdersEnabled()) {
                this.showNotification(window.ordersUnavailableMessage || 'Заказы временно недоступны', 'error');
                return;
            }

            const addons = (dish.addons || [])
                .filter(addon => (addon.quantity || 0) > 0)
                .map(addon => {
                    const catalogPrice = parseFloat(addon.catalogPrice ?? addon.price);

                    return {
                        id: addon.id,
                        name: addon.name,
                        catalogPrice,
                        price: this.modeUnit(catalogPrice),
                        quantity: Math.max(1, parseInt(addon.quantity, 10) || 1),
                        calories: addon.calories || 0,
                        proteins: addon.proteins || 0,
                        fats: addon.fats || 0,
                        carbs: addon.carbs || 0,
                    };
                });

            const catalogPrice = parseFloat(dish.catalogPrice ?? dish.basePrice ?? dish.price);
            const basePrice = this.modeUnit(catalogPrice);
            const addonsTotal = addons.reduce((sum, addon) => sum + (addon.price * addon.quantity), 0);
            const unitPrice = basePrice + addonsTotal;
            const addonsKey = this.getAddonsKey(addons);

            const existingItem = this.items.find(item =>
                item.type === 'dish'
                && item.id === dish.id
                && this.getAddonsKey(item.addons || []) === addonsKey
            );

            if (existingItem) {
                existingItem.quantity++;
            } else {
                this.items.push({
                    type: 'dish',
                    id: dish.id,
                    name: dish.name,
                    catalogPrice,
                    basePrice: basePrice,
                    price: unitPrice,
                    image: dish.image,
                    quantity: 1,
                    addons: addons,
                    weight: dish.weight || null,
                    calories: dish.calories || 0,
                    proteins: dish.proteins || 0,
                    fats: dish.fats || 0,
                    carbs: dish.carbs || 0,
                    sauce_name: dish.sauce_name || null,
                    sauce_weight: dish.sauce_weight || null,
                    sauce_calories: dish.sauce_calories || 0,
                    sauce_proteins: dish.sauce_proteins || 0,
                    sauce_fats: dish.sauce_fats || 0,
                    sauce_carbs: dish.sauce_carbs || 0
                });
            }

            this.saveCart();
            this.touchPricing();
            this.showNotification('Блюдо добавлено в корзину');
        },

        getAddonsKey(addons) {
            return [...addons]
                .map(addon => `${addon.id}:${addon.quantity || 1}`)
                .sort()
                .join('|');
        },

        productQuantity(item, product) {
            return Math.max(1, parseInt(product.quantity, 10) || 1) * item.quantity;
        },

        productLinePrice(item, product) {
            return parseFloat(product.price) * this.productQuantity(item, product);
        },

        addonsNutrition(addons = []) {
            return addons.reduce((totals, addon) => {
                const quantity = addon.quantity || 1;

                totals.calories += (addon.calories || 0) * quantity;
                totals.proteins += (addon.proteins || 0) * quantity;
                totals.fats += (addon.fats || 0) * quantity;
                totals.carbs += (addon.carbs || 0) * quantity;

                return totals;
            }, { calories: 0, proteins: 0, fats: 0, carbs: 0 });
        },

        itemNutrition(item) {
            const addons = this.addonsNutrition(item.addons || []);

            return {
                calories: (item.calories || 0) + (item.sauce_calories || 0) + addons.calories,
                proteins: (item.proteins || 0) + (item.sauce_proteins || 0) + addons.proteins,
                fats: (item.fats || 0) + (item.sauce_fats || 0) + addons.fats,
                carbs: (item.carbs || 0) + (item.sauce_carbs || 0) + addons.carbs,
            };
        },

        // Добавить напиток в корзину
        addDrink(drink) {
            if (!this.isOrdersEnabled()) {
                this.showNotification(window.ordersUnavailableMessage || 'Заказы временно недоступны', 'error');
                return;
            }
            const existingItem = this.items.find(item => item.type === 'drink' && item.id === drink.id);
            
            if (existingItem) {
                existingItem.quantity++;
            } else {
                this.items.push({
                    type: 'drink',
                    id: drink.id,
                    name: drink.name,
                    catalogPrice: parseFloat(drink.catalogPrice ?? drink.price),
                    price: this.modeUnit(drink.catalogPrice ?? drink.price),
                    image: drink.image,
                    quantity: 1,
                    volume: drink.volume || null,
                    calories: drink.calories || 0,
                    proteins: drink.proteins || 0,
                    fats: drink.fats || 0,
                    carbs: drink.carbs || 0
                });
            }
            
            this.saveCart();
            this.touchPricing();
            this.showNotification('Напиток добавлен в корзину');
        },

        // Добавить собранный боул в корзину
        addBowl(products, type = 'bowl') {
            if (!this.isOrdersEnabled()) {
                this.showNotification(window.ordersUnavailableMessage || 'Заказы временно недоступны', 'error');
                return;
            }
            if (!products || products.length === 0) {
                this.showNotification(type === 'breakfast' ? 'Выберите продукты для завтрака' : 'Выберите продукты для боула', 'error');
                return;
            }

            const bowlId = Date.now();
            const normalizedProducts = products.map((product) => {
                const catalogPrice = parseFloat(product.catalogPrice ?? product.price);

                return {
                    ...product,
                    catalogPrice,
                    price: this.modeUnit(catalogPrice),
                };
            });
            const totalPrice = normalizedProducts.reduce((sum, p) => sum + parseFloat(p.price) * (p.quantity || 1), 0);
            const totalCalories = products.reduce((sum, p) => sum + (p.calories || 0) * (p.quantity || 1), 0);
            const totalProteins = products.reduce((sum, p) => sum + (p.proteins || 0) * (p.quantity || 1), 0);
            const totalFats = products.reduce((sum, p) => sum + (p.fats || 0) * (p.quantity || 1), 0);
            const totalCarbs = products.reduce((sum, p) => sum + (p.carbs || 0) * (p.quantity || 1), 0);
            const isBreakfast = type === 'breakfast';

            this.items.push({
                type,
                id: bowlId,
                name: isBreakfast ? 'Собранный завтрак' : 'Собранный боул',
                catalogPrice: totalPrice,
                price: totalPrice,
                quantity: 1,
                products: normalizedProducts,
                calories: totalCalories,
                proteins: totalProteins,
                fats: totalFats,
                carbs: totalCarbs
            });

            this.saveCart();
            this.touchPricing();
            this.showNotification(isBreakfast ? 'Завтрак добавлен в корзину' : 'Боул добавлен в корзину');
        },

        // Увеличить количество
        increaseQuantity(index) {
            if (this.items[index]) {
                this.items[index].quantity++;
                this.items = [...this.items];
                this.touchPricing();
                this.saveCart();
            }
        },

        // Уменьшить количество
        decreaseQuantity(index) {
            if (this.items[index] && this.items[index].quantity > 1) {
                this.items[index].quantity--;
                this.items = [...this.items];
                this.touchPricing();
                this.saveCart();
            }
        },

        // Удалить товар
        removeItem(index) {
            this.items.splice(index, 1);
            this.items = [...this.items];
            this.touchPricing();
            this.saveCart();
            this.showNotification('Товар удален из корзины');
        },

        // Очистить корзину
        clearCart() {
            if (confirm('Вы уверены, что хотите очистить корзину?')) {
                this.items = [];
                this.touchPricing();
                this.saveCart();
                this.showNotification('Корзина очищена');
            }
        },

        // Сохранить корзину в localStorage
        saveCart() {
            localStorage.setItem('bowlance_cart', JSON.stringify(this.items));
        },

        // Получить общее количество товаров
        get totalItems() {
            void this.pricingVersion;

            return this.items.reduce((sum, item) => sum + item.quantity, 0);
        },

        // Получить общую сумму
        get totalPrice() {
            void this.pricingVersion;

            return calculateSubtotalFromItems(this.items);
        },

        get subtotal() {
            return this.totalPrice;
        },

        get pickupTotalPreview() {
            const { pickup, cartTotal } = getDiscountConfig();

            return calculateTotalForType('pickup', this.subtotal, pickup, cartTotal);
        },

        get deliveryTotalPreview() {
            const { pickup, cartTotal } = getDiscountConfig();

            return calculateTotalForType('delivery', this.subtotal, pickup, cartTotal);
        },

        get deliveryFee() {
            return calculateDeliveryFee(this.subtotal, 'delivery');
        },

        get deliveryFeeHint() {
            return buildDeliveryFeeHint(this.subtotal, getDiscountLabels());
        },

        get pickupHint() {
            const { pickup } = getDiscountConfig();

            return buildPickupHint(this.subtotal, pickup, getDiscountLabels());
        },

        get deliveryHint() {
            const { cartTotal } = getDiscountConfig();

            return buildDeliveryHint(this.subtotal, cartTotal, getDiscountLabels());
        },

        get minTotalPreview() {
            return Math.min(this.pickupTotalPreview, this.deliveryTotalPreview);
        },

        get pickupBadge() {
            const { pickup } = getDiscountConfig();

            return buildPickupBadge(pickup, getDiscountLabels());
        },

        get deliveryBadge() {
            const { cartTotal } = getDiscountConfig();

            return buildDeliveryBadge(this.subtotal, cartTotal, getDiscountLabels());
        },

        get deliveryFeeBadge() {
            return buildDeliveryFeeBadge(this.subtotal, getDiscountLabels());
        },

        get summaryChips() {
            const scope = window.orderMode === 'delivery'
                ? 'delivery'
                : (window.orderMode === 'onsite' ? 'pickup' : 'all');

            return buildSummaryChips(this.subtotal, getDiscountLabels(), scope);
        },

        get hasSummaryDetails() {
            return this.summaryChips.length > 0 || this.subtotal > 0;
        },

        get pickupDiscountAmount() {
            return getDiscountAmountForType('pickup', this.subtotal);
        },

        get deliveryDiscountAmount() {
            return getDiscountAmountForType('delivery', this.subtotal);
        },

        get footerPreviewPath() {
            return this.deliveryTotalPreview <= this.pickupTotalPreview ? 'delivery' : 'pickup';
        },

        get footerDeliveryFee() {
            void this.pricingVersion;

            return getFooterDeliveryFeeBeforeSelection(this.subtotal);
        },

        get footerDiscountAmount() {
            void this.pricingVersion;

            return getFooterDiscountAmountBeforeSelection();
        },

        get footerTotal() {
            void this.pricingVersion;

            return getFooterTotalBeforeSelection(this.subtotal);
        },

        get deliveryMethodSummary() {
            return buildDeliveryMethodSummary(this.subtotal, getDiscountLabels());
        },

        get pickupMethodSummary() {
            return buildPickupMethodSummary(this.subtotal, getDiscountLabels());
        },

        get dineInMethodSummary() {
            return buildDineInMethodSummary(this.subtotal, getDiscountLabels());
        },

        // Получить общую пищевую ценность
        get totalNutrition() {
            return this.items.reduce((totals, item) => {
                const nutrition = this.itemNutrition(item);

                totals.calories += nutrition.calories * item.quantity;
                totals.proteins += nutrition.proteins * item.quantity;
                totals.fats += nutrition.fats * item.quantity;
                totals.carbs += nutrition.carbs * item.quantity;

                return totals;
            }, { calories: 0, proteins: 0, fats: 0, carbs: 0 });
        },

        // Показать уведомление
        showNotification(message, type = 'success') {
            // Простое уведомление (можно заменить на toast-библиотеку)
            const event = new CustomEvent('cart-notification', {
                detail: { message, type }
            });
            window.dispatchEvent(event);
        },

        // Открыть drawer
        openDrawer() {
            if (!this.isOrdersEnabled()) {
                this.showNotification(window.ordersUnavailableMessage || 'Заказы временно недоступны', 'error');
                return;
            }
            this.isOpen = true;
        },

        // Закрыть drawer
        closeDrawer() {
            this.isOpen = false;
        },

        // Обновить CSRF-токен (используется при автоматическом ретрае после 419)
        async refreshCsrfToken() {
            try {
                const response = await fetch('/csrf-token', {
                    headers: { 'Accept': 'application/json' },
                });
                if (response.ok) {
                    const data = await response.json();
                    const meta = document.querySelector('meta[name="csrf-token"]');
                    if (meta && data.token) {
                        meta.setAttribute('content', data.token);
                        return data.token;
                    }
                }
            } catch (e) {}
            return null;
        },

        // Оформить заказ
        async checkout(customerData, isRetry = false) {
            if (!this.isOrdersEnabled()) {
                this.showNotification(window.ordersUnavailableMessage || 'Заказы временно недоступны', 'error');
                return false;
            }
            if (this.items.length === 0) {
                this.showNotification('Корзина пуста', 'error');
                return false;
            }

            // Верификация не нужна для самовывоза и метода "звонок менеджера"
            const deliveryType = customerData.deliveryType ?? customerData.delivery_type ?? 'delivery';
            const isOnPremise = deliveryType === 'pickup' || deliveryType === 'dine_in';
            if (isOnPremise) {
                customerData = resetDeliveryFields(customerData);
            }
            const phoneVerificationEnabled = window.phoneVerificationEnabled !== false;
            const verificationMethod = isOnPremise
                ? null
                : (customerData.verification_method || (phoneVerificationEnabled ? 'sms' : 'callback'));
            const skipsPhoneVerification = isOnPremise || verificationMethod === 'callback';

            if (!skipsPhoneVerification && !customerData.verification_request_id) {
                this.showNotification('Необходимо верифицировать номер телефона', 'error');
                return false;
            }

            try {
                // Подготовка данных заказа
                const deliveryCity = (customerData.deliveryCity ?? customerData.delivery_city ?? '').toString().trim() || null;
                const deliveryStreet = (customerData.deliveryStreet ?? customerData.delivery_street ?? '').toString().trim() || null;
                const deliveryHouse = (customerData.deliveryHouse ?? customerData.delivery_house ?? '').toString().trim() || null;
                const deliveryTime = customerData.deliveryTime ?? customerData.delivery_time ?? null;

                const normalizePhone = window.normalizePhone
                    || ((phone) => String(phone ?? '').replace(/[^\d+]/g, ''));

                const orderData = {
                    customer_name: customerData.name,
                    customer_phone: normalizePhone(customerData.phone),
                    customer_email: customerData.email || null,
                    delivery_type: deliveryType,
                    delivery_city: deliveryCity,
                    delivery_street: deliveryStreet,
                    delivery_house: deliveryHouse,
                    delivery_time: deliveryTime || null,
                    entrance: customerData.entrance || null,
                    floor: customerData.floor || null,
                    apartment: customerData.apartment || null,
                    intercom: customerData.intercom || null,
                    courier_comment: customerData.courierComment || null,
                    receiver_phone: customerData.receiverPhone || null,
                    leave_at_door: customerData.leaveAtDoor || false,
                    comment: customerData.comment || null,
                    promo_code: customerData.promoCode || customerData.promo_code || null,
                    payment_method: customerData.paymentMethod || customerData.payment_method || 'cash',
                    verification_method: verificationMethod,
                    verification_request_id: skipsPhoneVerification ? null : customerData.verification_request_id,
                    confirm_switch_user: customerData.confirm_switch_user || false,
                    personal_data_consent: customerData.personalDataConsent || customerData.personal_data_consent || false,
                    items: this.items.map(item => ({
                        type: item.type,
                        id: item.id,
                        name: item.name,
                        price: item.price,
                        quantity: item.quantity,
                        calories: item.calories,
                        proteins: item.proteins,
                        fats: item.fats,
                        carbs: item.carbs,
                        products: item.products || null,
                        addons: item.addons || null,
                    })),
                };

                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                if (!csrfMeta) {
                    this.showNotification('Ошибка: отсутствует CSRF-токен. Обновите страницу.', 'error');
                    return false;
                }

                const response = await fetch('/orders', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfMeta.getAttribute('content'),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(orderData),
                });

                if (response.status === 419) {
                    if (!isRetry) {
                        // Автоматически обновляем токен и делаем один повтор запроса
                        const newToken = await this.refreshCsrfToken();
                        if (newToken) {
                            return this.checkout(customerData, true);
                        }
                    }
                    this.showNotification('Сессия истекла. Обновите страницу (F5) и повторите попытку.', 'error');
                    window.dispatchEvent(new CustomEvent('save-checkout-draft'));
                    setTimeout(() => window.location.reload(), 1500);
                    return false;
                }

                // Получаем JSON ответ
                const result = await response.json();
                
                // Логируем для отладки
                console.log('Ответ сервера:', result);

                if (result.success) {
                    this.items = [];
                    this.saveCart();
                    this.closeDrawer();
                    try {
                        sessionStorage.removeItem('bowlance_checkout_draft');
                    } catch (e) {}

                    return result.order;
                } else if (result.requires_confirmation) {
                    // Return special object indicating confirmation is needed
                    const error = new Error(result.message || 'Требуется подтверждение');
                    error.requires_confirmation = true;
                    error.target_user = result.target_user;
                    throw error;
                } else if (result.errors?.order_mode || result.message === 'Сначала выберите способ заказа.') {
                    this.showNotification(result.message || 'Сначала выберите способ заказа.', 'error');
                    window.dispatchEvent(new CustomEvent('save-checkout-draft'));
                    setTimeout(() => {
                        window.location.href = window.orderModeUrl || '/';
                    }, 1200);

                    return false;
                } else {
                    throw new Error(result.message || 'Ошибка при оформлении заказа');
                }
            } catch (error) {
                // Re-throw if it has requires_confirmation flag
                if (error.requires_confirmation) {
                    throw error;
                }
                this.showNotification(error.message || 'Ошибка при оформлении заказа', 'error');
                return false;
            }
        }
    }
}
