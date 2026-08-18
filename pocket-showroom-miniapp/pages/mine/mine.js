// pages/mine/mine.js
// My Page

const app = getApp();
const config = require('../../config');

Page({
    data: {
        myStores: [],
        loading: true,
        version: config.version
    },

    onShow: function () {
        this.loadMyStores();
    },

    loadMyStores: function () {
        this.setData({ loading: true });
        app.loadMyStores().then(stores => {
            this.setData({ myStores: stores, loading: false });
        }).catch(() => {
            this.setData({ loading: false });
        });
    },

    goToMyStore: function (e) {
        const storeId = e.currentTarget.dataset.id;
        if (storeId) {
            wx.navigateTo({
                url: `/pages/store/store?storeId=${storeId}`
            });
        }
    },

    editStore: function (e) {
        const storeId = e.currentTarget.dataset.id;
        wx.navigateTo({
            url: `/pages/register/register?mode=edit&storeId=${storeId}`
        });
    },

    goToRegister: function () {
        wx.navigateTo({
            url: '/pages/register/register'
        });
    },

    onShareAppMessage: function (options) {
        let store = this.data.myStores[0];
        if (options && options.from === 'button' && options.target && options.target.dataset && options.target.dataset.id) {
            const tapped = this.data.myStores.find(s => s._id === options.target.dataset.id);
            if (tapped) store = tapped;
        }
        if (store) {
            return {
                title: store.storeName,
                path: `/pages/store/store?storeId=${store._id}`,
                imageUrl: store.logo || ''
            };
        }
        return {
            title: 'Pocket Showroom',
            path: '/pages/index/index'
        };
    }
});
