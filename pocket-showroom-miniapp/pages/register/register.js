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
            description: '',
            lang: '',
            contacts: {
                phone: '',
                wechatQr: '',
                custom: []
            }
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
                const storeContacts = store.contacts || {};
                this.setData({
                    existingId: store._id,
                    form: {
                        storeName: store.storeName || '',
                        websiteUrl: store.websiteUrl || '',
                        logo: store.logo || '',
                        description: store.description || '',
                        lang: store.lang || '',
                        contacts: {
                            phone: storeContacts.phone || '',
                            wechatQr: storeContacts.wechatQr || '',
                            custom: storeContacts.custom || []
                        }
                    }
                });
            }
        }).catch(err => {
            console.error('Failed to load existing store', err);
        });
    },

    /**
     * Language picker (required): 'zh' Chinese luxury skin / 'en' default skin
     */
    onLangPick: function (e) {
        this.setData({ 'form.lang': e.currentTarget.dataset.lang });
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
     * Choose and upload a WeChat QR code image to cloud storage
     */
    onChooseWechatQr: function () {
        if (!biz.checkCloudAvailable()) {
            wx.showToast({ title: 'Cloud not available', icon: 'none' });
            return;
        }
        wx.chooseImage({
            count: 1,
            sizeType: ['compressed'],
            sourceType: ['album', 'camera'],
            success: (res) => {
                const filePath = res.tempFilePaths[0];
                const cloudPath = 'store-contacts/' + Date.now() + '-' + Math.floor(Math.random() * 100000) + '.jpg';
                wx.showLoading({ title: 'Uploading...' });
                wx.cloud.uploadFile({
                    cloudPath: cloudPath,
                    filePath: filePath,
                    success: (up) => {
                        wx.hideLoading();
                        this.setData({ 'form.contacts.wechatQr': up.fileID });
                    },
                    fail: () => {
                        wx.hideLoading();
                        wx.showToast({ title: 'Upload failed', icon: 'none' });
                    }
                });
            }
        });
    },

    /**
     * Remove the uploaded WeChat QR image
     */
    onRemoveWechatQr: function () {
        this.setData({ 'form.contacts.wechatQr': '' });
    },

    /**
     * Add a custom contact row
     */
    onAddCustomContact: function () {
        const custom = this.data.form.contacts.custom.slice();
        custom.push({ label: '', value: '' });
        this.setData({ 'form.contacts.custom': custom });
    },

    /**
     * Remove a custom contact row by index
     */
    onRemoveCustomContact: function (e) {
        const index = e.currentTarget.dataset.index;
        const custom = this.data.form.contacts.custom.filter((item, i) => i !== index);
        this.setData({ 'form.contacts.custom': custom });
    },

    /**
     * Handle custom contact input (label / value) by row index.
     * Avoids object spread / computed properties (@babel runtime not built).
     */
    onCustomInput: function (e) {
        const index = e.currentTarget.dataset.index;
        const field = e.currentTarget.dataset.field;
        const custom = this.data.form.contacts.custom.slice();
        if (field === 'label') {
            custom[index] = { label: e.detail.value, value: custom[index].value };
        } else {
            custom[index] = { label: custom[index].label, value: e.detail.value };
        }
        this.setData({ 'form.contacts.custom': custom });
    },

    /**
     * Submit form
     */
    onSubmit: function () {
        const form = this.data.form;

        // Basic validation
        if (!form.lang) {
            wx.showToast({ title: '请选择界面语言 / Choose UI language', icon: 'none', duration: 2500 });
            return;
        }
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

        // Normalize websiteUrl to scheme + host only (strip any /wp-json/... path).
        // Users often paste the full ping URL (e.g. https://site.com/wp-json/pocket-showroom/v1/ping);
        // keeping the path makes the cloud proxy double-prefix and return a 404.
        const originMatch = url.match(/^(https?:\/\/[^\/]+)/);
        if (originMatch) {
            url = originMatch[1];
            form.websiteUrl = url; // keep local form reference in sync
            this.setData({ 'form.websiteUrl': url });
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
        // Build contacts payload, dropping empty custom rows and empty fields.
        const rawContacts = form.contacts || {};
        const custom = (rawContacts.custom || []).filter(c => {
            return (c.label || '').trim() !== '' || (c.value || '').trim() !== '';
        }).map(c => ({
            label: (c.label || '').trim(),
            value: (c.value || '').trim()
        }));
        const contacts = {
            phone: (rawContacts.phone || '').trim(),
            wechatQr: rawContacts.wechatQr || '',
            custom: custom
        };
        const storeData = {
            storeName: form.storeName.trim(),
            websiteUrl: form.websiteUrl.trim().replace(/\/+$/, ''),
            logo: form.logo.trim(),
            description: form.description.trim(),
            lang: form.lang,
            contacts: contacts,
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
