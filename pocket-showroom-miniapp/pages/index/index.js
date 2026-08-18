// pages/index/index.js
const app = getApp();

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
