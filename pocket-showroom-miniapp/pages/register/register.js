// pages/register/register.js
// Register / Edit Showroom

const api = require('../../utils/api');
const app = getApp();
const biz = require('../../utils/biz');

Page({
    data: {
        isEdit: false,
        existingId: '',
        form: {
            storeName: '',
            websiteUrl: '',
            logo: '',
            description: ''
        },
        verifyStatus: '',    // 'success' | 'error' | ''
        verifyMessage: '',
        submitting: false
    },

    onLoad: function (options) {
        if (options.mode === 'edit') {
            this.setData({ isEdit: true, existingId: options.storeId || '' });
            this.loadExistingData();
        }
        wx.setNavigationBarTitle({
            title: options.mode === 'edit' ? 'Edit Showroom' : 'Register Showroom'
        });
    },

    /**
     * Load existing store data (edit mode)
     * Uses storeId from options when provided, otherwise falls back to first store
     */
    loadExistingData: function () {
        const fetchStore = this.data.existingId
            ? wx.cloud.database().collection('stores').doc(this.data.existingId).get().then(res => res.data)
            : app.loadMyStore();

        fetchStore.then(store => {
            if (store) {
                this.setData({
                    existingId: store._id,
                    form: {
                        storeName: store.storeName || '',
                        websiteUrl: store.websiteUrl || '',
                        logo: store.logo || '',
                        description: store.description || ''
                    }
                });
            }
        }).catch(err => {
            console.error('Failed to load existing store', err);
        });
    },

    /**
     * Input handler
     */
    onInput: function (e) {
        const field = e.currentTarget.dataset.field;
        // Avoid computed property names: enhanced compilation would inject
        // @babel/runtime helpers which are not built in this project
        const update = {};
        update['form.' + field] = e.detail.value;
        this.setData(update);
    },

    /**
     * Submit form
     */
    onSubmit: function () {
        const form = this.data.form;

        // Basic validation
        if (!form.storeName.trim()) {
            wx.showToast({ title: 'Name is required', icon: 'error' });
            return;
        }
        if (!form.websiteUrl.trim()) {
            wx.showToast({ title: 'URL is required', icon: 'error' });
            return;
        }

        // Ensure URL starts with https://
        let url = form.websiteUrl.trim();
        if (!url.startsWith('http://') && !url.startsWith('https://')) {
            url = 'https://' + url;
            this.setData({ 'form.websiteUrl': url });
        }


        // M4: Block http://
        if (url.startsWith('http://')) {
            wx.showToast({ title: 'HTTPS is required', icon: 'error' });
            return;
        }

        // Check if looks like email
        if (url.includes('@')) {
            wx.showToast({ title: 'Please enter Website URL, not Email', icon: 'none', duration: 3000 });
            return;
        }

        // Basic URL format check
        if (!url.includes('.')) {
            wx.showToast({ title: 'Invalid URL format', icon: 'error' });
            return;
        }


        this.setData({ submitting: true, verifyStatus: '', verifyMessage: '' });

        // Verify the website has PS plugin installed
        api.pingWebsite(url).then(data => {
            if (data.status === 'ok' && data.plugin === 'pocket-showroom') {
                this.setData({
                    verifyStatus: 'success',
                    verifyMessage: `✅ Verified! Site: ${data.site} (v${data.version})`

                });
                // Verification passed, save to cloud database
                this.saveStore(form);
            } else {
                // Plugin check failed but site reachable
                wx.showModal({
                    title: 'Verification Failed',
                    content: 'Pocket Showroom plugin not found. Save anyway?',
                    confirmText: 'Save',
                    cancelText: 'Cancel',
                    success: (res) => {
                        if (res.confirm) {
                            this.saveStore(form);
                        } else {
                            this.setData({
                                submitting: false,
                                verifyStatus: 'error',
                                verifyMessage: '❌ Plugin not found'
                            });
                        }
                    }
                });
            }
        }).catch(err => {
            console.error('Website verification failed', err);


            // Connection failed - Allow force save
            const errorMsg = err.message || 'Unknown error';
            wx.showModal({
                title: 'Connection Failed',
                content: `Error: ${errorMsg}\n\nCannot verify website automatically. Force save to cloud?`,
                confirmText: 'Save',
                cancelText: 'Cancel',
                success: (res) => {
                    if (res.confirm) {
                        this.saveStore(form);
                    } else {
                        this.setData({
                            submitting: false,
                            verifyStatus: 'error',
                            verifyMessage: `❌ ${errorMsg}`
                        });
                    }
                }
            });
        });
    },

    /**
     * Save store to cloud database
     */
    saveStore: function (form) {
        if (!biz.checkCloudAvailable()) {
            wx.showToast({ title: 'Cloud not available', icon: 'none' });
            this.setData({ submitting: false });
            return;
        }
        const db = wx.cloud.database();
        const storeData = {
            storeName: form.storeName.trim(),
            websiteUrl: form.websiteUrl.trim().replace(/\/+$/, ''),
            logo: form.logo.trim(),
            description: form.description.trim(),
            updatedAt: db.serverDate()
        };

        let promise;

        if (this.data.isEdit && this.data.existingId) {
            // Update
            promise = db.collection('stores').doc(this.data.existingId).update({
                data: storeData
            });
        } else {
            // Create new
            storeData.createdAt = db.serverDate();
            storeData.status = 1; // Active immediately
            promise = db.collection('stores').add({
                data: storeData
            });
        }

        promise.then(() => {
            // Refresh global store list
            app.loadMyStores();

            wx.showToast({
                title: this.data.isEdit ? 'Saved!' : 'Registered!',
                icon: 'success'
            });

            this.setData({ submitting: false });

            // Navigate back after delay
            setTimeout(() => {
                wx.navigateBack();
            }, 1500);
        }).catch(err => {
            console.error('Save failed', err);
            this.setData({ submitting: false });
            wx.showToast({ title: 'Save failed, try again', icon: 'error' });
        });
    }
});
