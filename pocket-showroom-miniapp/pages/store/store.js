// pages/store/store.js
// Store Showroom Page — Display Banner + Product Grid

const api = require('../../utils/api');
const biz = require('../../utils/biz');
const imgcache = require('../../utils/imgcache');
const i18n = require('../../utils/i18n');

Page({
    data: {
        storeId: '',
        storeInfo: null,
        banner: {},
        categories: [],
        products: [],
        activeCategory: '',
        searchKeyword: '',
        page: 1,
        hasMore: true,
        loading: false,
        hasContact: false,
        lang: 'en',
        L: i18n.strings('en')
    },

    onLoad: function (options) {
        const storeId = options.storeId;
        if (!storeId) {
            wx.showToast({ title: 'Showroom not found', icon: 'error' });
            return;
        }
        // Category pre-filter (e.g. from category page navigation)
        if (options.category) {
            this.setData({ activeCategory: options.category });
        }
        this.setData({ storeId });
        this.loadStoreInfo(storeId);
    },

    /**
     * Load store info from cloud database, then load products
     */
    loadStoreInfo: function (storeId) {
        if (!biz.checkCloudAvailable()) return;
        const db = wx.cloud.database();
        db.collection('stores').doc(storeId).get().then(res => {
            const store = res.data;
            const hasContact = !!(store.contactWeChat || store.contactEmail || store.contactPhone);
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

            // Set navigation bar title
            wx.setNavigationBarTitle({ title: store.storeName || 'Showroom' });

            // Load Banner, Categories and Products
            this.loadBanner(store.websiteUrl);
            this.loadCategories(store.websiteUrl);
            this.loadProducts(store.websiteUrl, true);
        }).catch(err => {
            console.error('Failed to load store', err);
            wx.showToast({ title: 'Showroom not found', icon: 'error' });
        });
    },

    /**
     * Load Banner
     */
    loadBanner: function (baseUrl) {
        api.getBanner(baseUrl).then(data => {
            this.setData({ banner: data });
        }).catch(err => {
            console.error('Failed to load banner', err);
        });
    },

    /**
     * Load Categories
     */
    loadCategories: function (baseUrl) {
        api.getCategories(baseUrl).then(data => {
            this.setData({ categories: data.categories || [] });
        }).catch(err => {
            console.error('Failed to load categories', err);
        });
    },

    /**
     * Load product list
     * @param {string} baseUrl
     * @param {boolean} reset - Whether to reset the list
     */
    loadProducts: function (baseUrl, reset = false) {
        if (this.data.loading) return;

        const page = reset ? 1 : this.data.page;
        this.setData({ loading: true });

        api.getProducts(baseUrl, {
            page: page,
            per_page: 12,
            category: this.data.activeCategory,
            search: this.data.searchKeyword
        }).then(data => {
            let newProducts = data.items || [];

            // Image cloud cache: cached thumbs render via CDN fileID;
            // misses render with original URL first, swapped in after background sync
            const synced = imgcache.resolve(newProducts.map(p => p.thumbnail), (newMap) => {
                const products = this.data.products.map(p =>
                    p.thumbnail && newMap[p.thumbnail]
                        ? Object.assign({}, p, { thumbSrc: newMap[p.thumbnail] })
                        : p);
                this.setData({ products });
            });
            newProducts = newProducts.map(p =>
                p.thumbnail && synced[p.thumbnail]
                    ? Object.assign({}, p, { thumbSrc: synced[p.thumbnail] })
                    : p);

            this.setData({
                products: reset ? newProducts : this.data.products.concat(newProducts),
                page: page + 1,
                hasMore: page < data.total_pages,
                loading: false
            });
        }).catch(err => {
            console.error('Failed to load products', err);
            this.setData({ loading: false });
            wx.showToast({ title: err.message || 'Load failed', icon: 'none', duration: 3000 });
        });
    },

    /**
     * Category filter
     */
    filterCategory: function (e) {
        const slug = e.currentTarget.dataset.slug;
        this.setData({ activeCategory: slug, searchKeyword: '' });
        this.loadProducts(this.data.storeInfo.websiteUrl, true);
    },

    /**
     * Search input
     */
    onSearchInput: function (e) {
        this.setData({ searchKeyword: e.detail.value });
    },

    /**
     * Search confirm
     */
    onSearchConfirm: function () {
        this.setData({ activeCategory: '' });
        this.loadProducts(this.data.storeInfo.websiteUrl, true);
    },

    /**
     * Clear search
     */
    clearSearch: function () {
        this.setData({ searchKeyword: '', activeCategory: '' });
        this.loadProducts(this.data.storeInfo.websiteUrl, true);
    },

    /**
     * Go to product detail
     */
    goToDetail: function (e) {
        const productId = e.currentTarget.dataset.id;
        wx.navigateTo({
            url: `/pages/detail/detail?storeId=${this.data.storeId}&productId=${productId}`
        });
    },

    /**
     * Pull down refresh
     */
    onPullDownRefresh: function () {
        if (this.data.storeInfo) {
            this.loadProducts(this.data.storeInfo.websiteUrl, true);
        }
        wx.stopPullDownRefresh();
    },

    /**
     * Reach bottom - load more
     */
    onReachBottom: function () {
        if (this.data.hasMore && this.data.storeInfo) {
            this.loadProducts(this.data.storeInfo.websiteUrl, false);
        }
    },

    // ===== Contact Actions =====



    contactWeChat: function () {
        biz.handleWeChat(this.data.storeInfo.contactWeChat);
    },

    contactEmail: function () {
        biz.handleEmail(this.data.storeInfo.contactEmail);
    },

    contactPhone: function () {
        biz.handlePhone(this.data.storeInfo.contactPhone);
    },

    /**
     * WeChat share — share this showroom
     */
    onShareAppMessage: function () {
        const store = this.data.storeInfo;
        const storeName = store ? store.storeName : 'Pocket Showroom';
        return {
            title: storeName,
            path: `/pages/store/store?storeId=${this.data.storeId}`,
            imageUrl: this.data.banner.backgroundUrl || (store ? store.logo : '')
        };
    },

    /**
     * WeChat share — share to moments (Timeline)
     */
    onShareTimeline: function () {
        const store = this.data.storeInfo;
        const storeName = store ? store.storeName : 'Pocket Showroom';
        return {
            title: storeName,
            query: `storeId=${this.data.storeId}`,
            imageUrl: this.data.banner.backgroundUrl || (store ? store.logo : '')
        };
    }
});
