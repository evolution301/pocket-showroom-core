// utils/i18n.js
// Bilingual UI strings for the mini program.
// 'zh' renders the Chinese luxury skin (mirrors the evergocasa.cn plugin UI),
// 'en' keeps the original modern skin.

const dict = {
    en: {
        search: 'Search products...',
        all: 'All',
        loading: 'Loading...',
        allLoaded: 'All products loaded',
        noProducts: 'No Products',
        noProductsHint: "This showroom hasn't uploaded any products yet",
        wechat: 'WeChat',
        email: 'Email',
        phone: 'Phone',
        wechatInquiry: 'WeChat Inquiry',
        model: 'Model',
        specs: 'Specifications',
        desc: 'Description',
        material: 'Material',
        moq: 'MOQ',
        loading40: 'Loading (40HQ)',
        leadTime: 'Lead Time',
        categories: 'Categories',
        products: 'products',
        noCategories: 'No categories'
    },
    zh: {
        search: '搜索产品…',
        all: '全部',
        loading: '加载中…',
        allLoaded: '已呈现全部产品',
        noProducts: '暂无产品',
        noProductsHint: '该展厅尚未上传产品',
        wechat: '微信',
        email: '邮箱',
        phone: '电话',
        wechatInquiry: '微信询盘',
        model: '型号',
        specs: '产品规格',
        desc: '产品描述',
        material: '材质',
        moq: '起订量',
        loading40: '装柜量 (40HQ)',
        leadTime: '交期',
        categories: '产品系列',
        products: '件产品',
        noCategories: '暂无分类'
    }
};

/**
 * Return the string table for a language code.
 * Unknown codes fall back to English.
 * @param {string} lang - 'zh' | 'en'
 * @returns {Object}
 */
const strings = (lang) => dict[lang] || dict.en;

module.exports = { strings };
