// pages/index/index.js
const app = getApp();
const config = require('../../config');

Page({
    data: {
        myStores: [],
        loading: true
    },

    onLoad: function () {
        // Initial load handled by onShow
    },

    onShow: function () {
        // Refresh store list on show (may have just registered/edited)
        this.loadMyStores();
    },

    /**
     * Load current user's store list
     */
    loadMyStores: function () {
        this.setData({ loading: true });
        app.loadMyStores().then(stores => {
            this.setData({
                myStores: stores,
                loading: false
            });
        }).catch(() => {
            this.setData({ loading: false });
        });
    },

    /**
     * Go to a showroom (tap on store card)
     */
    goToMyStore: function (e) {
        const storeId = e.currentTarget.dataset.id;
        if (storeId) {
            wx.navigateTo({
                url: `/pages/store/store?storeId=${storeId}`
            });
        }
    },

    /**
     * Edit store info
     */
    editMyStore: function (e) {
        const storeId = e.currentTarget.dataset.id;
        wx.navigateTo({
            url: `/pages/register/register?mode=edit&storeId=${storeId}`
        });
    },

    /**
     * Go to register (add another showroom)
     */
    goToRegister: function () {
        wx.navigateTo({
            url: '/pages/register/register'
        });
    },

    /**
     * Browse a demo showroom (for reviewers / first-time visitors).
     * Fetches one active registered showroom from the platform (any user's
     * store can be the sample); falls back to the built-in demo store.
     */
    goToDemoStore: function () {
        wx.showLoading({ title: 'Loading...', mask: true });
        wx.cloud.callFunction({
            name: 'syncImages',
            data: { demo: true },
            success: (res) => {
                const sid = (res.result && res.result.ok && res.result.store)
                    ? res.result.store._id : config.demoStoreId;
                wx.navigateTo({ url: '/pages/store/store?storeId=' + sid });
            },
            fail: () => {
                wx.navigateTo({ url: '/pages/store/store?storeId=' + config.demoStoreId });
            },
            complete: () => wx.hideLoading()
        });
    },

    /**
     * WeChat share - share the tapped showroom (or the first one)
     */
    onShareAppMessage: function (options) {
        let store = this.data.myStores[0];
        if (options && options.from === 'button' && options.target && options.target.dataset && options.target.dataset.id) {
            const tapped = this.data.myStores.find(s => s._id === options.target.dataset.id);
            if (tapped) store = tapped;
        }
        if (store) {
            return {
                title: store.storeName || 'Pocket Showroom',
                path: `/pages/store/store?storeId=${store._id}`,
                imageUrl: store.logo || ''
            };
        }
        return {
            title: 'Pocket Showroom - Your Product Catalog',
            path: '/pages/index/index'
        };
    }
});
