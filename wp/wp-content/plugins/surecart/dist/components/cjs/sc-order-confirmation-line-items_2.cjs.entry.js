'use strict';

Object.defineProperty(exports, '__esModule', { value: true });

const index = require('./index-be4abba1.js');
const consumer = require('./consumer-b58230e6.js');
const index$1 = require('./index-f3933112.js');
const price = require('./price-9dddd853.js');
const tax = require('./tax-1568db23.js');
require('./currency-b438c76d.js');

const scOrderConfirmationLineItemsCss = ":host{display:block}.line-items{display:grid;gap:var(--sc-spacing-small)}.line-item{display:grid;gap:var(--sc-spacing-small)}.fee__description{opacity:0.75}";
const ScOrderConfirmationLineItemsStyle0 = scOrderConfirmationLineItemsCss;

const ScOrderConfirmationLineItems = class {
    constructor(hostRef) {
        index.registerInstance(this, hostRef);
        this.order = undefined;
        this.loading = undefined;
    }
    render() {
        var _a, _b;
        if (!!this.loading) {
            return (index.h("sc-line-item", null, index.h("sc-skeleton", { style: { 'width': '50px', 'height': '50px', '--border-radius': '0' }, slot: "image" }), index.h("sc-skeleton", { slot: "title", style: { width: '120px', display: 'inline-block' } }), index.h("sc-skeleton", { slot: "description", style: { width: '60px', display: 'inline-block' } }), index.h("sc-skeleton", { style: { width: '120px', display: 'inline-block' }, slot: "price" }), index.h("sc-skeleton", { style: { width: '60px', display: 'inline-block' }, slot: "price-description" })));
        }
        const items = (((_b = (_a = this.order) === null || _a === void 0 ? void 0 : _a.line_items) === null || _b === void 0 ? void 0 : _b.data) || []);
        const { regular, bundleParents, componentsByParent } = index$1.groupBundleLineItems(items);
        const orderedItems = [...bundleParents, ...regular];
        return (index.h("div", { class: { 'confirmation-summary': true } }, index.h("div", { class: "line-items", part: "line-items" }, orderedItems.map(item => {
            var _a, _b, _c, _d, _e, _f;
            const product = (_a = item === null || item === void 0 ? void 0 : item.price) === null || _a === void 0 ? void 0 : _a.product;
            const isBundle = !!(product === null || product === void 0 ? void 0 : product.bundle);
            return (index.h("div", { class: "line-item", key: item.id }, index.h("sc-product-line-item", { image: product === null || product === void 0 ? void 0 : product.line_item_image, name: product === null || product === void 0 ? void 0 : product.name, price: (_b = item === null || item === void 0 ? void 0 : item.price) === null || _b === void 0 ? void 0 : _b.name, variant: item === null || item === void 0 ? void 0 : item.variant_display_options, editable: false, removable: false, quantity: item.quantity, fees: (_c = item === null || item === void 0 ? void 0 : item.fees) === null || _c === void 0 ? void 0 : _c.data, note: item === null || item === void 0 ? void 0 : item.display_note, amount: item.ad_hoc_display_amount ? item.ad_hoc_display_amount : item.subtotal_display_amount, scratch: !item.ad_hoc_display_amount && (item === null || item === void 0 ? void 0 : item.scratch_display_amount), trial: (_d = item === null || item === void 0 ? void 0 : item.price) === null || _d === void 0 ? void 0 : _d.trial_text, interval: `${(_e = item === null || item === void 0 ? void 0 : item.price) === null || _e === void 0 ? void 0 : _e.short_interval_text} ${(_f = item === null || item === void 0 ? void 0 : item.price) === null || _f === void 0 ? void 0 : _f.short_interval_count_text}`, purchasableStatus: item === null || item === void 0 ? void 0 : item.purchasable_status_display, sku: item === null || item === void 0 ? void 0 : item.sku, bundleComponents: isBundle ? componentsByParent[item.id] || [] : [] })));
        }))));
    }
};
consumer.openWormhole(ScOrderConfirmationLineItems, ['order', 'busy', 'loading', 'empty'], false);
ScOrderConfirmationLineItems.style = ScOrderConfirmationLineItemsStyle0;

const scOrderConfirmationTotalsCss = ":host{display:block}";
const ScOrderConfirmationTotalsStyle0 = scOrderConfirmationTotalsCss;

const ScOrderConfirmationTotals = class {
    constructor(hostRef) {
        index.registerInstance(this, hostRef);
        this.order = undefined;
    }
    renderDiscountLine() {
        var _a, _b, _c, _d, _e, _f, _g, _h, _j, _k, _l, _m, _o, _p;
        if (!((_c = (_b = (_a = this.order) === null || _a === void 0 ? void 0 : _a.discount) === null || _b === void 0 ? void 0 : _b.promotion) === null || _c === void 0 ? void 0 : _c.code)) {
            return null;
        }
        let humanDiscount = '';
        if ((_e = (_d = this.order) === null || _d === void 0 ? void 0 : _d.discount) === null || _e === void 0 ? void 0 : _e.coupon) {
            humanDiscount = price.getHumanDiscount((_g = (_f = this.order) === null || _f === void 0 ? void 0 : _f.discount) === null || _g === void 0 ? void 0 : _g.coupon);
        }
        return (index.h("sc-line-item", { style: { marginTop: 'var(--sc-spacing-small)' } }, index.h("span", { slot: "description" }, wp.i18n.__('Discount', 'surecart'), index.h("br", null), ((_k = (_j = (_h = this.order) === null || _h === void 0 ? void 0 : _h.discount) === null || _j === void 0 ? void 0 : _j.promotion) === null || _k === void 0 ? void 0 : _k.code) && (index.h("sc-tag", { type: "success", size: "small" }, (_o = (_m = (_l = this.order) === null || _l === void 0 ? void 0 : _l.discount) === null || _m === void 0 ? void 0 : _m.promotion) === null || _o === void 0 ? void 0 : _o.code))), humanDiscount && (index.h("span", { class: "coupon-human-discount", slot: "price-description" }, "(", humanDiscount, ")")), index.h("span", { slot: "price" }, (_p = this.order) === null || _p === void 0 ? void 0 : _p.discounts_display_amount)));
    }
    renderCheckoutFees(checkout) {
        var _a, _b, _c, _d;
        if (!((_b = (_a = checkout === null || checkout === void 0 ? void 0 : checkout.checkout_fees) === null || _a === void 0 ? void 0 : _a.data) === null || _b === void 0 ? void 0 : _b.length)) {
            return null;
        }
        return (index.h(index.Fragment, null, (_d = (_c = checkout === null || checkout === void 0 ? void 0 : checkout.checkout_fees) === null || _c === void 0 ? void 0 : _c.data) === null || _d === void 0 ? void 0 : _d.map(fee => (index.h("sc-line-item", { key: fee === null || fee === void 0 ? void 0 : fee.id }, index.h("span", { slot: "description" }, fee === null || fee === void 0 ? void 0 : fee.description), index.h("span", { slot: "price" }, fee === null || fee === void 0 ? void 0 : fee.display_amount))))));
    }
    renderShippingFees(checkout) {
        var _a, _b, _c, _d;
        if (!((_b = (_a = checkout === null || checkout === void 0 ? void 0 : checkout.shipping_fees) === null || _a === void 0 ? void 0 : _a.data) === null || _b === void 0 ? void 0 : _b.length)) {
            return null;
        }
        return (index.h(index.Fragment, null, (_d = (_c = checkout === null || checkout === void 0 ? void 0 : checkout.shipping_fees) === null || _c === void 0 ? void 0 : _c.data) === null || _d === void 0 ? void 0 : _d.map(fee => (index.h("sc-line-item", { key: fee === null || fee === void 0 ? void 0 : fee.id }, index.h("span", { slot: "description" }, fee === null || fee === void 0 ? void 0 : fee.description), index.h("span", { slot: "price" }, fee === null || fee === void 0 ? void 0 : fee.display_amount))))));
    }
    render() {
        var _a, _b, _c, _d, _e, _f, _g, _h, _j, _k, _l, _m, _o, _p, _q, _r, _s, _t, _u, _v, _w, _x, _y, _z, _0, _1, _2, _3, _4, _5, _6, _7, _8, _9, _10, _11, _12;
        const shippingMethod = (_b = (_a = this.order) === null || _a === void 0 ? void 0 : _a.selected_shipping_choice) === null || _b === void 0 ? void 0 : _b.shipping_method;
        const shippingMethodName = shippingMethod === null || shippingMethod === void 0 ? void 0 : shippingMethod.name;
        return (index.h("div", { key: 'dce3f8ba5952f62c71d6ec8264ed8f58992c3b07', class: { 'line-item-totals': true } }, ((_c = this.order) === null || _c === void 0 ? void 0 : _c.subtotal_amount) !== ((_d = this.order) === null || _d === void 0 ? void 0 : _d.total_amount) && (index.h(index.Fragment, { key: '108b2f5fdd72a2cd0a2bd463ff76ff50d0a154d7' }, index.h("sc-line-item", { key: '25b7871c85defc673d040779e9a43a0fb4baf45d' }, index.h("span", { key: '89848e5f33b4b871b634123730415e6e56b09490', slot: "description" }, wp.i18n.__('Subtotal', 'surecart')), index.h("span", { key: '7e7eab0d24bd99309e1e15c6e9822a9884621b16', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_e = this.order) === null || _e === void 0 ? void 0 : _e.subtotal_display_amount)), this.renderCheckoutFees(this.order))), !!((_f = this.order) === null || _f === void 0 ? void 0 : _f.trial_amount) && (index.h("sc-line-item", { key: 'af2898d627bbd32b332494b184481965535beb5c' }, index.h("span", { key: '6261827c08fcca2173ed8fa884828636a9cca56c', slot: "description" }, wp.i18n.__('Trial', 'surecart')), index.h("span", { key: '6f214844ecc0a884f59c6e4e94fce73f796b0a7f', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_g = this.order) === null || _g === void 0 ? void 0 : _g.trial_display_amount))), !!((_h = this.order) === null || _h === void 0 ? void 0 : _h.discounts) && (index.h("sc-line-item", { key: 'f3c90b0256059934e824226dcb8e14327e8c3fdb' }, index.h("span", { key: '620cdff0b910c2f0569d3b23708682573adb18fd', slot: "description" }, wp.i18n.__('Discounts', 'surecart')), index.h("span", { key: 'c12772bd9a022a7f8087efc92646fb0f5a0e30d9', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_j = this.order) === null || _j === void 0 ? void 0 : _j.discounts_display))), !!((_m = (_l = (_k = this.order) === null || _k === void 0 ? void 0 : _k.discount) === null || _l === void 0 ? void 0 : _l.promotion) === null || _m === void 0 ? void 0 : _m.code) && (index.h("sc-line-item", { key: '5af33cb186e084b078484845ff217d5d79588231' }, index.h("span", { key: 'c9e893393d0e2839ca342c3d24a5122b9c511b46', slot: "description" }, wp.i18n.__('Discount', 'surecart'), index.h("br", { key: '7da7b5f9dd37b4cc05841c578158e35272772b2e' }), index.h("sc-tag", { key: '6ca31593dac5a43da6d34153a81c1e727c082125', type: "success" }, wp.i18n.__('Coupon:', 'surecart'), " ", (_q = (_p = (_o = this.order) === null || _o === void 0 ? void 0 : _o.discount) === null || _p === void 0 ? void 0 : _p.promotion) === null || _q === void 0 ? void 0 :
            _q.code)), index.h("span", { key: 'fb10e80cd262e2fb45213ba7a97c6b919add5281', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_r = this.order) === null || _r === void 0 ? void 0 : _r.discounts_display_amount))), !!((_s = this.order) === null || _s === void 0 ? void 0 : _s.shipping_amount) && (index.h(index.Fragment, { key: 'd5945919111681404489446f0b033f3991cfccbd' }, index.h("sc-line-item", { key: '7f9cccf1abb9b441d28b1d96181cd2c664507960' }, index.h("span", { key: '713a505511ed3aff3190565062cf6bacf557bb0f', slot: "description" }, `${wp.i18n.__('Shipping', 'surecart')} ${shippingMethodName ? `(${shippingMethodName})` : ''}`), index.h("span", { key: '3d348e7acccf3457cfddd422b13af34b575e5870', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_t = this.order) === null || _t === void 0 ? void 0 : _t.shipping_display_amount)), this.renderShippingFees(this.order))), tax.getTaxLines(this.order).map(line => {
            var _a, _b;
            return (index.h("sc-line-item", { key: `${line.label}-${line.rate}` }, index.h("span", { slot: "description" }, `${tax.formatTaxDisplay(line.label, ((_a = this.order) === null || _a === void 0 ? void 0 : _a.tax_status) === 'estimated')} ${tax.formatTaxLineDetail(line)}`), index.h("span", { slot: "price" }, line.display_amount), !!((_b = this.order) === null || _b === void 0 ? void 0 : _b.tax_inclusive_amount) && index.h("span", { slot: "price-description" }, `(${wp.i18n.__('included', 'surecart')})`)));
        }), index.h("sc-divider", { key: '659ffff0a385b9fc3dad319c37a6faa43d3299ad', style: { '--spacing': 'var(--sc-spacing-x-small)' } }), index.h("sc-line-item", { key: '083550b49fe626394b6298673c5f9fd201fabc6c', style: {
                'width': '100%',
                '--price-size': 'var(--sc-font-size-x-large)',
            } }, index.h("span", { key: '33cab95a42fba3373c39f676f495bb1d5b022ac8', slot: "title" }, wp.i18n.__('Total', 'surecart')), index.h("span", { key: '9b8187f0048995f1ceeb7210b8f90cfefc15f993', slot: "price" }, (_u = this.order) === null || _u === void 0 ? void 0 : _u.total_display_amount), index.h("span", { key: 'f6c6160e5e41a19b5d96fb335434f393fe410dd9', slot: "currency" }, (_v = this.order) === null || _v === void 0 ? void 0 : _v.currency)), !!((_w = this.order) === null || _w === void 0 ? void 0 : _w.proration_amount) && (index.h("sc-line-item", { key: '6ba4c5a573ca5045de014e22b3bfb8a57309abdb' }, index.h("span", { key: '381f13cdf93e7589bb9df8c4daacbd9a684c9c1f', slot: "description" }, wp.i18n.__('Proration Credit', 'surecart')), index.h("span", { key: 'f1b2ddedc23e668c8de03cc770669ae16552c548', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_x = this.order) === null || _x === void 0 ? void 0 : _x.proration_display_amount))), !!((_y = this.order) === null || _y === void 0 ? void 0 : _y.applied_balance_amount) && (index.h("sc-line-item", { key: '25aea7520f79e296eb3dc415a04c6b566cfb37c7' }, index.h("span", { key: 'b8c362e983e45b360074cda524128038cae10c8e', slot: "description" }, wp.i18n.__('Applied Balance', 'surecart')), index.h("span", { key: '1ec0b05483612354c3ef2b0e6b11fa03f3b7967b', style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            }, slot: "price" }, (_z = this.order) === null || _z === void 0 ? void 0 : _z.applied_balance_display_amount))), !!((_0 = this.order) === null || _0 === void 0 ? void 0 : _0.credited_balance_amount) && (index.h("sc-line-item", { key: 'a41319c5f2b16269694a9579cdb7232008d800c7' }, index.h("span", { key: '31ee6a894965a3780c606671c8397b90e17385a1', slot: "description" }, wp.i18n.__('Credited Balance', 'surecart')), index.h("span", { key: 'b4d29b4ac6bc35d576c2151a432ed3a7999dbd3b', slot: "price", style: {
                'font-weight': 'var(--sc-font-weight-semibold)',
                'color': 'var(--sc-color-gray-800)',
            } }, (_1 = this.order) === null || _1 === void 0 ? void 0 : _1.credited_balance_display_amount))), ((_2 = this.order) === null || _2 === void 0 ? void 0 : _2.amount_due) !== ((_3 = this.order) === null || _3 === void 0 ? void 0 : _3.total_amount) && (index.h("sc-line-item", { key: '5ab64667db199b11b2fc3a1ac14c36fd147e8acb', style: {
                'width': '100%',
                '--price-size': 'var(--sc-font-size-x-large)',
            } }, index.h("span", { key: '0db72dba63db68916f6e6f3f4fa22565f7234d95', slot: "title" }, wp.i18n.__('Amount Due', 'surecart')), index.h("span", { key: '8afd7154674a85341c5cad896aec6f0a8aebbf60', slot: "price" }, (_4 = this.order) === null || _4 === void 0 ? void 0 : _4.amount_due_display_amount), index.h("span", { key: 'b957451634291d6faf2fa6531ffd7d92049b293a', slot: "currency" }, (_5 = this.order) === null || _5 === void 0 ? void 0 : _5.currency))), index.h("sc-divider", { key: '2dcdde78a5b710429869517e1c7749e893063298', style: { '--spacing': 'var(--sc-spacing-x-small)' } }), !!((_6 = this.order) === null || _6 === void 0 ? void 0 : _6.paid_amount) && (index.h("sc-line-item", { key: '38a12f4c8855135a024a82724c6afd6d63d96900', style: {
                'width': '100%',
                '--price-size': 'var(--sc-font-size-x-large)',
            } }, index.h("span", { key: '2d256b5823bacec87a31803c6b8d9bac461ddbb6', slot: "title" }, wp.i18n.__('Paid', 'surecart')), index.h("span", { key: 'cc143a55d3a685c07475c02dd096987f8373d3ad', slot: "price" }, (_7 = this.order) === null || _7 === void 0 ? void 0 : _7.paid_display_amount), index.h("span", { key: '3bafba410365ad2786d9f119c85d76ecf286e68d', slot: "currency" }, (_8 = this.order) === null || _8 === void 0 ? void 0 : _8.currency))), !!((_9 = this.order) === null || _9 === void 0 ? void 0 : _9.refunded_amount) && (index.h(index.Fragment, { key: 'ca0db2c9dfd6fcf987362093502784a9a0591e66' }, index.h("sc-line-item", { key: '21d76739b89e5af510a9c74bcdf02334eb015d7e', style: {
                'width': '100%',
                '--price-size': 'var(--sc-font-size-x-large)',
            } }, index.h("span", { key: 'b8e9a4784fe30aa4989a396b7a0ee7e5a7186849', slot: "description" }, wp.i18n.__('Refunded', 'surecart')), index.h("span", { key: 'fbfc6a97de4ee3b4cf2655540c339764a5e17a0a', slot: "price" }, (_10 = this.order) === null || _10 === void 0 ? void 0 : _10.refunded_display_amount)), index.h("sc-line-item", { key: 'a86cf8eeceb54ad29ebc552e626dd858c5a3f71e', style: {
                'width': '100%',
                '--price-size': 'var(--sc-font-size-x-large)',
            } }, index.h("span", { key: 'c8553d5fd8db22b15ac7a0b408717e7bda854793', slot: "title" }, wp.i18n.__('Net Payment', 'surecart')), index.h("span", { key: '920e82cbc3e1705430c2bbc41e9d07c58a4ef0d8', slot: "price" }, (_11 = this.order) === null || _11 === void 0 ? void 0 : _11.net_paid_display_amount)))), ((_12 = this.order) === null || _12 === void 0 ? void 0 : _12.tax_reverse_charged_amount) > 0 && (index.h("sc-line-item", { key: 'c808b047f5f7e1c989d890381f8e327e6d73a0de' }, index.h("span", { key: '0340db7ba6ce3882af5ecf133dd300a523af0a40', slot: "description" }, wp.i18n.__('*Tax to be paid on reverse charge basis', 'surecart'))))));
    }
};
consumer.openWormhole(ScOrderConfirmationTotals, ['order', 'busy', 'loading', 'empty'], false);
ScOrderConfirmationTotals.style = ScOrderConfirmationTotalsStyle0;

exports.sc_order_confirmation_line_items = ScOrderConfirmationLineItems;
exports.sc_order_confirmation_totals = ScOrderConfirmationTotals;

//# sourceMappingURL=sc-order-confirmation-line-items_2.cjs.entry.js.map