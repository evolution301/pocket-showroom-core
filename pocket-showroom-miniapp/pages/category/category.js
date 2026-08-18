// pages/category/category.js
// Category Filter Page

const api = require('../../utils/api');
const biz = require('../../utils/biz');

Page({
    data: {
        storeId: '',
        websiteUrl: '',
        categories: [],
        loading: true
    },

    onLoad: function (options) {
        const { storeId } = options;
        if (!storeId) return;

        this.setData({ storeId });

        // Get store website URL, then load categories
        if (!biz.checkCloudAvailable()) return;
        const db = wx.cloud.database();
        db.collection('stores').doc(storeId).get().then(res => {
            this.setData({ websiteUrl: res.data.websiteUrl });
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
