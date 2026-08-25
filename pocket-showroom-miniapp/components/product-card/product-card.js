// components/product-card/product-card.js
Component({
    /**
     * Component Properties
     */
    properties: {
        product: {
            type: Object,
            value: {}
        },
        // 'zh' renders the Chinese luxury skin, 'en' the default skin
        lang: {
            type: String,
            value: 'en'
        }
    },

    /**
     * Component Methods
     */
    methods: {
        goToDetail() {
            // Trigger event or navigate directly
            this.triggerEvent('click', { id: this.data.product.id });
        }
    }
});
