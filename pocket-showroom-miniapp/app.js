const config = require('./config.js');

App({
    globalData: {
        // Current store being browsed (set when entering via share link)
        currentStore: null,
        // User's first store (kept for backward compatibility)
        myStore: null,
        // All stores registered by the user (multi-store support)
        myStores: [],
        // User info
        userInfo: null,
        // Cloud development availability
        cloudReady: false
    },

    onLaunch: function () {
        // Initialize cloud development (with error handling)
        if (wx.cloud) {
            try {
                wx.cloud.init({
                    env: config.cloudEnv,
                    traceUser: true  // Track user visits
                });
                this.globalData.cloudReady = true;
                console.log('[App] Cloud init success');
            } catch (e) {
                console.warn('[App] Cloud init failed, some features unavailable:', e);
                this.globalData.cloudReady = false;
            }
        } else {
            console.warn('[App] Cloud not supported in current base library, use 2.2.3+');
            this.globalData.cloudReady = false;
        }
    },

    /**
     * Check if cloud development is available
     * @returns {boolean}
     */
    isCloudReady: function () {
        return this.globalData.cloudReady;
    },

    /**
     * Get current user's openid
     * @returns {Promise<string>}
     */
    getOpenId: function () {
        return new Promise((resolve, reject) => {
            if (!this.globalData.cloudReady) {
                console.warn('[App] Cloud not available, cannot get openId');
                reject(new Error('Cloud not available'));
                return;
            }
            if (this.globalData.openId) {
                resolve(this.globalData.openId);
                return;
            }
            wx.cloud.callFunction({
                name: 'getOpenId',
                success: res => {
                    this.globalData.openId = res.result.openid;
                    resolve(res.result.openid);
                },
                fail: err => {
                    console.error('[App] Failed to get openId', err);
                    reject(err);
                }
            });
        });
    },

    /**
     * Load all stores registered by the current user
     * @returns {Promise<Array>}
     */
    loadMyStores: function () {
        return new Promise((resolve) => {
            // If cloud is not available, return empty list (show unregistered state)
            if (!this.globalData.cloudReady) {
                console.warn('[App] Cloud not available, skipping stores load');
                this.globalData.myStores = [];
                this.globalData.myStore = null;
                resolve([]);
                return;
            }

            // Get current user's real openid, then query all stores
            this.getOpenId().then(openId => {
                const db = wx.cloud.database();
                db.collection('stores').where({
                    _openid: openId
                }).get().then(res => {
                    this.globalData.myStores = res.data || [];
                    this.globalData.myStore = this.globalData.myStores[0] || null;
                    resolve(this.globalData.myStores);
                }).catch(err => {
                    console.error('[App] Failed to load stores', err);
                    this.globalData.myStores = [];
                    this.globalData.myStore = null;
                    resolve([]);
                });
            }).catch(err => {
                console.error('[App] Failed to get openId, cannot load stores', err);
                this.globalData.myStores = [];
                this.globalData.myStore = null;
                resolve([]);
            });
        });
    },

    /**
     * Load user's first store info (backward-compatible shortcut)
     * @returns {Promise<Object|null>}
     */
    loadMyStore: function () {
        return this.loadMyStores().then(stores => stores[0] || null);
    }
});
