// pages/category/category.js
// Category Filter Page

const api = require('../../utils/api');
const biz = require('../../utils/biz');
const i18n = require('../../utils/i18n');

Page({
    data: {
        storeId: '',
        websiteUrl: '',
        categories: [],
        loading: true,
        lang: 'en',
        L: i18n.strings('en')
    },

    onLoad: function (options) {
        const { storeId } = options;
        if (!storeId) return;

        this.setData({ storeId });

        // Get store website URL, then load categories
        if (!biz.checkCloudAvailable()) return;
        const db = wx.cloud.database();
        db.collection('stores').doc(storeId).get().then(res => {
            const lang = res.data.lang === 'zh' ? 'zh' : 'en';
            this.setData({ websiteUrl: res.data.websiteUrl, lang: lang, L: i18n.strings(lang) });
            if (lang === 'zh') {
                wx.setNavigationBarColor({ frontColor: '#000000', backgroundColor: '#f4f0e8' });
            }
            return api.getCategories(res.data.websiteUrl);
        }).then(data => {
            this.setData({
                categories: data.categories || [],
                loading: false
            });
        }).catch(err => {
            console.error('Failed to load categories', err);
            this.setData({ loading: false });
        });
    },

    /**
     * Select category → navigate to store page with auto-filter
     */
    selectCategory: function (e) {
        const slug = e.currentTarget.dataset.slug;
        wx.navigateTo({
            url: `/pages/store/store?storeId=${this.data.storeId}&category=${slug}`
        });
    }
});
