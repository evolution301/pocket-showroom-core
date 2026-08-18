// components/product-card/product-card.js
Component({
    /**
     * Component Properties
     */
    properties: {
        product: {
            type: Object,
            value: {}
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
