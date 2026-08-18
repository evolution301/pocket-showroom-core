// utils/imgcache.js
// Image cloud cache frontend layer: resolves WordPress URLs to cloud fileIDs.
// Architecture (timeout-proof): heavy download/upload runs on the CLIENT (no 3s
// cloud-fn limit); the cloud function only does lightweight db query/register.
// Strategy: render immediately with cached fileIDs; misses render with original
// URL and are synced in background, then swapped in via onUpdate callback.

const CACHE_KEY = 'ps_img_map';
const MAX_ENTRIES = 2000;   // localStorage cap
const QUERY_CHUNK = 50;     // per query call (db `in` limit 100)
let memMap = null;

function loadMap() {
    if (memMap) return memMap;
    try {
        memMap = wx.getStorageSync(CACHE_KEY) || {};
    } catch (e) {
        memMap = {};
    }
    return memMap;
}

function saveMap() {
    try {
        const keys = Object.keys(memMap);
        if (keys.length > MAX_ENTRIES) {
            // Trim oldest half (insertion order approximates recency)
            const keep = keys.slice(keys.length - 1500);
            const next = {};
            keep.forEach(k => { next[k] = memMap[k]; });
            memMap = next;
        }
        wx.setStorageSync(CACHE_KEY, memMap);
    } catch (e) { /* storage full or unavailable: keep memory-only */ }
}

// djb2 hash for unique cloudPath (client has no crypto module)
function simpleHash(s) {
    let h = 5381;
    for (let i = 0; i < s.length; i++) h = ((h << 5) + h + s.charCodeAt(i)) >>> 0;
    return h.toString(16);
}

/**
 * Client-side sync of one image: downloadFile -> uploadFile -> register mapping.
 */
function clientSyncOne(url, done) {
    wx.downloadFile({
        url: url,
        success: (dl) => {
            if (dl.statusCode !== 200 || !dl.tempFilePath) return done(null);
            const m = url.match(/\.(jpe?g|png|webp|gif)(\?|#|$)/i);
            const ext = (m ? m[1] : 'jpg').replace('jpeg', 'jpg');
            wx.cloud.uploadFile({
                cloudPath: 'img/c' + simpleHash(url) + '.' + ext,
                filePath: dl.tempFilePath,
                success: (up) => {
                    wx.cloud.callFunction({
                        name: 'syncImages',
                        data: { register: { url, fileID: up.fileID } },
                        complete: () => done(up.fileID)
                    });
                },
                fail: () => done(null)
            });
        },
        fail: () => done(null)
    });
}

/**
 * Resolve a list of image URLs.
 * @param {string[]} urls - original WordPress image URLs
 * @param {function} onUpdate - called with {url: fileID} when background sync finishes
 * @returns {object} synced - {url: fileID} for URLs already cached (render these now)
 */
function resolve(urls, onUpdate) {
    const map = loadMap();
    const synced = {};
    const missing = [];

    (urls || []).forEach(u => {
        if (!u || u.indexOf('cloud://') === 0) return;
        if (map[u]) synced[u] = map[u];
        else missing.push(u);
    });

    if (missing.length > 0 && typeof onUpdate === 'function') {
        // Background sync; never blocks rendering.
        console.log('[imgcache] resolve total=' + (urls || []).length + ' missing=' + missing.length);

        // 1. Query already-cached mappings (lightweight cloud fn call)
        for (let i = 0; i < missing.length; i += QUERY_CHUNK) {
            const chunk = missing.slice(i, i + QUERY_CHUNK);
            wx.cloud.callFunction({
                name: 'syncImages',
                data: { urls: chunk },
                success: (res) => {
                    const qmap = (res.result && res.result.map) || {};
                    const changed = {};
                    const still = [];
                    chunk.forEach(u => {
                        if (qmap[u]) { memMap[u] = qmap[u]; changed[u] = qmap[u]; }
                        else still.push(u);
                    });
                    if (Object.keys(changed).length > 0) { saveMap(); onUpdate(changed); }
                    // 2. Client-side download+upload the rest, then register
                    still.forEach(u => clientSyncOne(u, (fileID) => {
                        if (fileID) {
                            memMap[u] = fileID;
                            saveMap();
                            const one = {}; one[u] = fileID;
                            onUpdate(one);
                        }
                    }));
                },
                fail: (e) => {
                    console.warn('[imgcache] query fail:', e.errMsg);
                    // Fallback: client-sync everything in this chunk
                    chunk.forEach(u => clientSyncOne(u, (fileID) => {
                        if (fileID) {
                            memMap[u] = fileID;
                            saveMap();
                            const one = {}; one[u] = fileID;
                            onUpdate(one);
                        }
                    }));
                }
            });
        }
    }

    return synced;
}

/**
 * Pick the best src for one URL: synced map -> local map -> original URL.
 */
function pick(url, synced) {
    if (!url) return url;
    if (url.indexOf('cloud://') === 0) return url;
    if (synced && synced[url]) return synced[url];
    const map = loadMap();
    return map[url] || url;
}

module.exports = { resolve, pick };
