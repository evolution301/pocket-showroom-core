// utils/api.js
// API request wrapper — calls WordPress REST API via cloud function proxy
// Solves the issue of Mini Program real devices unable to directly connect to overseas servers

/**
 * Request WordPress REST API via cloud function proxy
 * @param {string} baseUrl - Store website URL (e.g. https://evergocasa.com)
 * @param {string} endpoint - API endpoint path (e.g. /products)
 * @param {object} params - Query parameters
 * @returns {Promise<object>}
 */
const config = require('../config.js');

// Simple in-memory cache
const memoryCache = {};

/**
 * Extract the origin (scheme + host) from a website URL.
 * Users often paste a full REST/ping URL such as:
 *   https://site.com/wp-json/pocket-showroom/v1/ping
 * Only the domain is needed — stripping any path prevents the
 * cloud proxy from double-prefixing /wp-json/... and returning 404.
 */
function normalizeOrigin(url) {
    if (!url) return '';
    const m = String(url).trim().match(/^(https?:\/\/[^\/]+)/);
    return m ? m[1] : String(url).trim();
}

/**
 * Request WordPress REST API via cloud function proxy
 * with Smart Caching 🚀
 */
function request(baseUrl, endpoint, params = {}, options = {}) {
    // Normalize baseUrl to scheme + host (strip any /wp-json/... path)
    baseUrl = normalizeOrigin(baseUrl);

    // 1. Generate Cache Key
    const cacheKey = `${baseUrl}${endpoint}?${JSON.stringify(params)}`;
    const now = Date.now();

    // 2. Check Cache
    if (config.cache.enable && !options.forceRefresh) {
        const cached = memoryCache[cacheKey];
        // Determine TTL based on endpoint type
        let ttl = config.cache.ttl.default;
        if (endpoint.includes('/products')) ttl = config.cache.ttl.products;
        if (endpoint.includes('/categories')) ttl = config.cache.ttl.categories;
        if (endpoint.includes('/banner')) ttl = config.cache.ttl.banner;

        if (cached && (now - cached.timestamp < ttl)) {
            console.log('[API] Cache Hit ⚡️:', endpoint);
            return Promise.resolve(cached.data);
        }
    }

    // 3. Network Request
    return new Promise((resolve, reject) => {
        // console.log('[API] Cloud proxy request:', baseUrl + endpoint);

        wx.cloud.callFunction({
            name: 'proxyApi',
            data: {
                baseUrl: baseUrl,
                endpoint: endpoint,
                params: params
            },
            success: (res) => {
                if (res.result && !res.result.error) {
                    // 4. Save to Cache
                    memoryCache[cacheKey] = {
                        data: res.result.data,
                        timestamp: now
                    };
                    resolve(res.result.data);
                } else {
                    const msg = (res.result && res.result.message) || 'Request failed';
                    console.warn('[API] Cloud error:', msg);
                    reject(new Error(msg));
                }
            },
            fail: (err) => {
                console.warn('[API] Cloud fail, fallback to direct:', err);
                // Fallback to direct request
                directRequest(baseUrl, endpoint, params)
                    .then(data => {
                        // Cache successful direct requests too
                        memoryCache[cacheKey] = {
                            data: data,
                            timestamp: now
                        };
                        resolve(data);
                    })
                    .catch(reject);
            }
        });
    });
}

/**
 * Direct request (fallback for development environment)
 */
function directRequest(baseUrl, endpoint, params = {}) {
    const base = baseUrl.replace(/\/+$/, '');
    const queryParts = [];
    for (const key in params) {
        if (params[key] !== '' && params[key] !== null && params[key] !== undefined) {
            queryParts.push(`${encodeURIComponent(key)}=${encodeURIComponent(params[key])}`);
        }
    }

    return new Promise((resolve, reject) => {
        // Helper to perform request with specific URL
        const performRequest = (reqUrl) => {
            return new Promise((res, rej) => {
                wx.request({
                    url: reqUrl,
                    method: 'GET',
                    timeout: 15000,
                    header: { 'Content-Type': 'application/json' },
                    success: (response) => {
                        if (response.statusCode === 200) {
                            res(response.data);
                        } else {
                            rej({ statusCode: response.statusCode });
                        }
                    },
                    fail: (err) => {
                        rej({ isNetworkError: true, err });
                    }
                });
            });
        };

        const standardUrl = `${base}/wp-json/${config.api.namespaces.standard}${endpoint}${queryParts.length > 0 ? '?' + queryParts.join('&') : ''}`;
        const legacyUrl = `${base}/wp-json/${config.api.namespaces.legacy}${endpoint}${queryParts.length > 0 ? '?' + queryParts.join('&') : ''}`;

        // 1. Try Standard URL
        // console.log('[API] Direct Request trying Standard:', standardUrl);
        performRequest(standardUrl)
            .then(resolve)
            .catch(err1 => {
                // If 404, try Legacy URL
                if (err1.statusCode === 404) {
                    console.log('[API] Standard failed (404), trying Legacy:', legacyUrl);
                    performRequest(legacyUrl)
                        .then(resolve)
                        .catch(err2 => {
                            // If Legacy also fails, reject with original or new error
                            reject(new Error(`Request failed: ${err2.statusCode || 'Network Error'}`));
                        });
                } else if (err1.isNetworkError) {
                    // Network error (e.g. timeout, DNS, SSL) -> No point retrying same host usually, but we could.
                    // For now, fail fast on network errors.
                    reject(new Error('Network error, please check your connection'));
                } else {
                    // Other server errors (500, 403, etc) -> return error
                    reject(new Error(`Request failed: ${err1.statusCode}`));
                }
            });
    });
}

/**
 * Verify if website has Pocket Showroom plugin installed
 */
function pingWebsite(websiteUrl) {
    return request(websiteUrl, '/ping');
}

/**
 * Get product list
 */
function getProducts(baseUrl, options = {}) {
    return request(baseUrl, '/products', {
        page: options.page || 1,
        per_page: options.per_page || 12,
        category: options.category || '',
        search: options.search || ''
    });
}

/**
 * Get single product detail
 */
function getProduct(baseUrl, productId) {
    return request(baseUrl, `/products/${productId}`);
}

/**
 * Get category list
 */
function getCategories(baseUrl) {
    return request(baseUrl, '/categories');
}

/**
 * Get Banner config
 */
function getBanner(baseUrl) {
    return request(baseUrl, '/banner');
}

module.exports = {
    request,
    pingWebsite,
    getProducts,
    getProduct,
    getCategories,
    getBanner
};
