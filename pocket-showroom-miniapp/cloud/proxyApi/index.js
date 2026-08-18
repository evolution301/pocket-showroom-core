// cloud/proxyApi/index.js
// Cloud function: Proxy requests to overseas WordPress REST API
// Solves the issue of Mini Program real devices unable to directly connect to overseas servers

const cloud = require('wx-server-sdk');
const got = require('got');

cloud.init({ env: cloud.DYNAMIC_CURRENT_ENV });

/**
 * Cloud function entry point
 * @param {object} event
 * @param {string} event.baseUrl - WordPress site URL (e.g. https://evergocasa.com)
 * @param {string} event.endpoint - API path (e.g. /products, /categories, /banner)
 * @param {object} event.params - Query parameters
 * @returns {object} Data returned from the API
 */
exports.main = async (event, context) => {
    const { baseUrl, endpoint, params = {} } = event;

    // Parameter validation
    if (!baseUrl || !endpoint) {
        return { error: true, message: 'Missing required parameter: baseUrl or endpoint' };
    }

    // ===== SSRF Protection =====
    // 1. Only allow HTTPS protocol
    if (!baseUrl.startsWith('https://')) {
        return { error: true, message: 'Only HTTPS protocol is supported' };
    }

    // 2. Only allow access to /wp-json/pocket-showroom/v1 API paths (prevent path traversal)
    const allowedEndpoints = ['/ping', '/products', '/categories', '/banner'];
    const endpointBase = endpoint.replace(/\/\d+$/, ''); // /products/123 -> /products
    if (!allowedEndpoints.includes(endpointBase)) {
        return { error: true, message: 'Access to this API path is not allowed' };
    }

    // 3. Block private IPs and localhost (prevent internal network scanning)
    try {
        const urlObj = new URL(baseUrl);
        const hostname = urlObj.hostname.toLowerCase();
        const blockedPatterns = [
            'localhost', '127.0.0.1', '0.0.0.0', '::1',
            '169.254.', '10.', '192.168.', 'metadata.google',
            'metadata.tencentyun.com'
        ];
        if (blockedPatterns.some(p => hostname === p || hostname.startsWith(p))) {
            return { error: true, message: 'Access to internal network addresses is not allowed' };
        }
        // Block 172.16.0.0/12 range
        if (/^172\.(1[6-9]|2\d|3[01])\./.test(hostname)) {
            return { error: true, message: 'Access to internal network addresses is not allowed' };
        }
    } catch (e) {
        return { error: true, message: 'Invalid website URL' };
    }

    // Build full URL for Standard Namespace
    const base = baseUrl.replace(/\/+$/, '');
    const standardApiUrl = `${base}/wp-json/pocket-showroom/v1${endpoint}`;
    const legacyApiUrl = `${base}/wp-json/ps/v1${endpoint}`;

    // Build query parameters
    const searchParams = {};
    for (const key in params) {
        if (params[key] !== '' && params[key] !== null && params[key] !== undefined) {
            searchParams[key] = params[key];
        }
    }

    /**
     * Helper function to perform request
     */
    const doRequest = async (url) => {
        return await got(url, {
            method: 'GET',
            searchParams: searchParams,
            responseType: 'json',
            timeout: { request: 15000 }, // 15s timeout
            retry: { limit: 0 }, // Do not auto-retry internally, we manage retries
            headers: {
                'User-Agent': 'PocketShowroom-CloudProxy/2.0'
            },
            followRedirect: false
        });
    };

    try {
        console.log('[proxyApi] Trying standard URL:', standardApiUrl);
        let response;

        try {
            // Try Standard URL
            response = await doRequest(standardApiUrl);
        } catch (err) {
            // If 404, try Legacy URL
            if (err.response && err.response.statusCode === 404) {
                console.log('[proxyApi] Standard URL failed (404), trying Legacy URL:', legacyApiUrl);
                response = await doRequest(legacyApiUrl);
            } else {
                throw err; // Re-throw other errors
            }
        }

        console.log('[proxyApi] Success:', response.statusCode);

        // M7: Handle explicit redirects (often due to firewall/login)
        if (response.statusCode >= 300 && response.statusCode < 400) {
            return {
                error: true,
                message: `Request blocked by redirection (${response.statusCode}). Please check if your site requires login or has security plugins blocking API access.`
            };
        }

        return { error: false, data: response.body };

    } catch (err) {
        console.error('[proxyApi] Failed:', err.message);

        let message = 'Request failed';
        if (err.code === 'ETIMEDOUT' || err.name === 'TimeoutError') {
            message = 'Server response timed out, please try again later';
        } else if (err.code === 'ENOTFOUND') {
            message = 'Website is unreachable, please check the URL';
        } else if (err.response) {
            message = `Server returned error: ${err.response.statusCode}`;
        }

        return { error: true, message: message };
    }
};
