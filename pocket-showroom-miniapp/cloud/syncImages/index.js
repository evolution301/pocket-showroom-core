// cloud/syncImages/index.js
// Image CDN cache: download WordPress images -> upload to cloud storage -> write url->fileID mapping
// Frontend renders via fileID (WeChat CDN), eliminating dependence on WordPress site speed

const cloud = require('wx-server-sdk');

cloud.init({ env: cloud.DYNAMIC_CURRENT_ENV });

const MAX_BATCH = 50;         // query-mode batch cap (db `in` limit is 100)

exports.main = async (event) => {
    const db = cloud.database();
    const _ = db.command;

    // Demo mode: return one active registered showroom (platform sample, not hardcoded)
    if (event.demo) {
        try {
            const res = await db.collection('stores').where({ status: 1 }).limit(1).get();
            if (res.data && res.data.length > 0) {
                const s = res.data[0];
                return { ok: true, store: { _id: s._id, storeName: s.storeName } };
            }
        } catch (e) { /* fall through */ }
        return { ok: false };
    }

    // Lightweight register mode: client already downloaded+uploaded, just write the mapping
    if (event.register) {
        const { url, fileID, size } = event.register;
        if (!url || !fileID) return { ok: false };
        try {
            // Dedup: skip add if another client already registered this url
            const dup = await db.collection('image_map').where({ url }).limit(1).get();
            if (!dup.data || dup.data.length === 0) {
                await db.collection('image_map').add({
                    data: { url, fileID, size: size || 0, createdAt: new Date() }
                });
            }
        } catch (e) { /* collection missing or transient: harmless */ }
        return { ok: true };
    }

    // Query mode: return existing mappings for given urls (lightweight)
    const { urls = [] } = event;
    if (!Array.isArray(urls) || urls.length === 0) return { map: {} };

    const batch = urls.slice(0, MAX_BATCH);
    const map = {};
    const errors = [];

    try {
        const existing = await db.collection('image_map').where({ url: _.in(batch) }).get();
        (existing.data || []).forEach(doc => { map[doc.url] = doc.fileID; });
    } catch (e) {
        try { await db.createCollection('image_map'); } catch (e2) { /* already exists */ }
        errors.push('query: ' + e.message);
    }

    return { map, errors };
};
