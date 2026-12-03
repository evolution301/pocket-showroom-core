/**
 * Global Configuration
 * Centralizes all constants and environment variables.
 */
const config = {
    // Cloud Development Environment ID
    cloudEnv: 'cloud1-9g33q2g2f724e7c3', // TODO: Make this dynamic if needed

    // App Version (mini program release; WP plugin version tracked in pocket-showroom-core.php)
    version: '3.5.4',

    // Demo showroom fallback: only used when cloud demo lookup fails.
    // Primary demo source is resolved live by syncImages cloud function ({demo:true}),
    // which returns an active registered showroom on the platform (any user's store).
    demoStoreId: '791e42c6698cbf3200068ea572b3a778',

    // API Configuration
    api: {
        timeout: 15000,
        retries: 2, // Number of retries for failed requests
        namespaces: {
            standard: 'pocket-showroom/v1',
            legacy: 'ps/v1'
        }
    },

    // Cache Configuration (Time to live in milliseconds)
    cache: {
        enable: true,
        ttl: {
            default: 10 * 60 * 1000, // 10 minutes
            products: 5 * 60 * 1000,  // 5 minutes
            categories: 24 * 60 * 60 * 1000, // 1 day (rarely changes)
            banner: 1 * 60 * 60 * 1000 // 1 hour
        }
    },

    // UI Configuration
    ui: {
        primaryColor: '#1a1a2e',
        secondaryColor: '#f0f0f0'
    }
};

module.exports = config;
