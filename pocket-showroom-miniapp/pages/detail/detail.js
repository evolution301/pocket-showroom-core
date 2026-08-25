// pages/detail/detail.js
// Product Detail Page

const api = require('../../utils/api');
const biz = require('../../utils/biz');
const imgcache = require('../../utils/imgcache');
const i18n = require('../../utils/i18n');

Page({
    data: {
        storeId: '',
        productId: '',
        storeInfo: null,
        product: null,
        currentImageIndex: 0,
        hasSpecs: false,
        hasContact: false,
        loading: true,
        lang: 'en',
        L: i18n.strings('en')
    },

    onLoad: function (options) {
        const { storeId, productId } = options;
        if (!storeId || !productId) {
            wx.showToast({ title: 'Invalid parameters', icon: 'error' });
            return;
        }
        this.setData({ storeId, productId });
        this.loadData(storeId, productId);
    },

    /**
     * Load store info and product detail
     */
    loadData: function (storeId, productId) {
        // 1. Get store info from cloud database
        if (!biz.checkCloudAvailable()) return;
        const db = wx.cloud.database();
        db.collection('stores').doc(storeId).get().then(res => {
            const store = res.data;
            const hasContact = !!(store.contactWeChat);
            const lang = store.lang === 'zh' ? 'zh' : 'en';

            this.setData({
                storeInfo: store,
                hasContact: hasContact,
                lang: lang,
                L: i18n.strings(lang)
            });

            // Chinese skin pairs with a cream navigation bar
            if (lang === 'zh') {
                wx.setNavigationBarColor({ frontColor: '#000000', backgroundColor: '#f4f0e8' });
            }

            // 2. Fetch product detail using store's websiteUrl
            return api.getProduct(store.websiteUrl, productId);
        }).then(product => {
            // Client-side HTML sanitization (defense in depth)
            // Remove script/iframe/form tags and on* event attributes
            if (product.description) {
                product.description = product.description
                    .replace(/<script[\s\S]*?<\/script>/gi, '')
                    .replace(/<iframe[\s\S]*?<\/iframe>/gi, '')
                    .replace(/<iframe[\s\S]*?\/>/gi, '')
                    .replace(/<form[\s\S]*?<\/form>/gi, '')
                    .replace(/\s+on\w+\s*=\s*["'][^"']*["']/gi, '')
                    .replace(/\s+on\w+\s*=\s*\S+/gi, '');
            }

            // Check if there are specifications
            const hasSpecs = !!(product.material || product.moq || product.loading || product.leadTime ||
                (product.sizeVariants && product.sizeVariants.length > 0) ||
                (product.dynamicSpecs && product.dynamicSpecs.length > 0));

            // Image cloud cache: gallery renders via CDN fileID when available
            const synced = imgcache.resolve(product.gallery, (newMap) => {
                const gallery = (this.data.product && this.data.product.gallery) || [];
                const gallerySrc = gallery.map(u => newMap[u] || u);
                this.setData({ 'product.gallerySrc': gallerySrc });
            });
            product.gallerySrc = (product.gallery || []).map(u => imgcache.pick(u, synced));

            this.setData({
                product: product,
                hasSpecs: hasSpecs,
                loading: false
            });

            // Set navigation bar title
            wx.setNavigationBarTitle({ title: product.title || 'Product Detail' });
        }).catch(err => {
            console.error('Failed to load product detail', err);
            this.setData({ loading: false });
            wx.showToast({ title: 'Load failed', icon: 'error' });
        });
    },

    /**
     * Swiper change handler
     */
    onSwiperChange: function (e) {
        this.setData({ currentImageIndex: e.detail.current });
    },

    /**
     * Preview full-size image
     */
    previewImage: function (e) {
        const index = e.currentTarget.dataset.index;
        wx.previewImage({
            current: this.data.product.gallery[index],
            urls: this.data.product.gallery
        });
    },

    // ===== Contact Actions =====



    contactWeChat: function () {
        biz.handleWeChat(this.data.storeInfo.contactWeChat);
    },

    /**
     * WeChat share — share this product
     */
    onShareAppMessage: function () {
        const product = this.data.product;
        const store = this.data.storeInfo;
        const title = product ? `${product.title} - ${store ? store.storeName : ''}` : 'Product Detail';

        return {
            title: title,
            path: `/pages/detail/detail?storeId=${this.data.storeId}&productId=${this.data.productId}`,
            imageUrl: product && product.gallery && product.gallery.length > 0 ? product.gallery[0] : ''
        };
    },

    /**
     * WeChat share — share to moments (Timeline)
     */
    onShareTimeline: function () {
        const product = this.data.product;
        const store = this.data.storeInfo;
        const title = product ? `${product.title} - ${store ? store.storeName : ''}` : 'Product Detail';

        return {
            title: title,
            query: `storeId=${this.data.storeId}&productId=${this.data.productId}`,
            imageUrl: product && product.gallery && product.gallery.length > 0 ? product.gallery[0] : ''
        };
    }
});
