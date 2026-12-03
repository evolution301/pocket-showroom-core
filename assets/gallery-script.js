/*!
 * Pocket Showroom Core — front-end gallery script
 * v3.7.0 (2026-09-18): ZERO-DEPENDENCY REWRITE
 *
 * WHY THIS FILE NO LONGER USES jQuery:
 *   The live site runs Seraphinite Accelerator, whose cached HTML page omitted
 *   the jquery-core / jquery-migrate script tags entirely. Every handler in the
 *   previous version lived inside jQuery(document).ready(...), so the very first
 *   line threw "ReferenceError: jQuery is not defined" and NOTHING was bound:
 *   product cards did not open the lightbox and Load More did nothing.
 *
 *   This rewrite is plain DOM/vanilla JS and therefore cannot be broken by
 *   jQuery being removed, deferred, combined or moved by any optimisation or
 *   caching plugin.
 *
 * CONFIG SOURCE (in order of priority):
 *   1. [data-ps-config] attribute on the gallery container (plain markup — an
 *      HTML optimiser never defers/strips an attribute)
 *   2. window.ps_ajax (wp_localize_script output — kept for backwards compat)
 *   3. built-in defaults
 *
 * NONCE SELF-HEALING:
 *   A cached page can serve a nonce older than the 12–24h WordPress window.
 *   When admin-ajax answers "-1"/403 the script transparently asks
 *   action=ps_refresh_nonce for a fresh one and retries once.
 */
(function () {
    'use strict';

    /* Idempotency guard: an optimiser may inject this file twice. */
    if (window.__psGalleryBooted) { return; }
    window.__psGalleryBooted = true;

    var DEFAULTS = {
        url: '',
        nonce: '',
        refresh_action: 'ps_refresh_nonce',
        watermark_text: '',
        i18n: {}
    };

    /* ------------------------------------------------------------------ *
     * CONFIG
     * ------------------------------------------------------------------ */

    function mergeConfig(base, extra) {
        if (!extra || typeof extra !== 'object') { return base; }
        for (var k in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, k)) { base[k] = extra[k]; }
        }
        return base;
    }

    function readConfig() {
        var cfg = mergeConfig({}, DEFAULTS);
        var holder = document.querySelector('[data-ps-config]');
        if (holder) {
            var raw = holder.getAttribute('data-ps-config');
            if (raw) {
                try {
                    var parsed = JSON.parse(raw);
                    if (parsed && parsed.url) { mergeConfig(cfg, parsed); }
                } catch (e) { /* malformed attribute → fall through */ }
            }
        }
        if (!cfg.url && typeof window.ps_ajax !== 'undefined' && window.ps_ajax) {
            mergeConfig(cfg, window.ps_ajax);
        }
        if (!cfg.url) { cfg.url = '/wp-admin/admin-ajax.php'; }
        return cfg;
    }

    var CFG = readConfig();

    function psI18n(key, fallback) {
        return (CFG.i18n && CFG.i18n[key]) ? CFG.i18n[key] : fallback;
    }

    /* ------------------------------------------------------------------ *
     * SMALL HELPERS
     * ------------------------------------------------------------------ */

    function $(sel, root) { return (root || document).querySelector(sel); }
    function $$(sel, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(sel));
    }

    function on(root, type, selector, handler, opts) {
        root.addEventListener(type, function (e) {
            var target = e.target;
            if (!target || !target.closest) { return; }
            var el = target.closest(selector);
            if (el && root.contains(el)) { handler.call(el, e, el); }
        }, opts || false);
    }

    function hasClass(el, cls) { return !!el && el.classList.contains(cls); }
    function addClass(el, cls) { if (el) { el.classList.add(cls); } }
    function removeClass(el, cls) { if (el) { el.classList.remove(cls); } }

    function isVisible(el) {
        return !!el && el.offsetWidth + el.offsetHeight > 0 &&
            window.getComputedStyle(el).display !== 'none';
    }

    function debounce(fn, delay) {
        var timer;
        return function () {
            var ctx = this, args = arguments;
            clearTimeout(timer);
            timer = setTimeout(function () { fn.apply(ctx, args); }, delay);
        };
    }

    /* Fade helper replacing jQuery fadeIn/fadeOut (no animation plugin needed) */
    function fadeIn(el, ms) {
        if (!el) { return; }
        el.style.transition = 'none';
        el.style.opacity = '0';
        el.style.display = 'block';
        /* force reflow so the transition below actually runs */
        void el.offsetWidth;
        el.style.transition = 'opacity ' + (ms || 200) + 'ms ease';
        el.style.opacity = '1';
    }

    function fadeOut(el, ms, done) {
        if (!el) { return; }
        el.style.transition = 'opacity ' + (ms || 300) + 'ms ease';
        el.style.opacity = '0';
        setTimeout(function () {
            el.style.display = 'none';
            el.style.transition = 'none';
            el.style.opacity = '';
            if (done) { done(); }
        }, ms || 300);
    }

    /* ------------------------------------------------------------------ *
     * AJAX (fetch + abort-based timeout, replacing $.ajax)
     * ------------------------------------------------------------------ */

    function post(body, timeoutMs) {
        var ctrl = ('AbortController' in window) ? new AbortController() : null;
        var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, timeoutMs || 15000) : null;

        var payload = new URLSearchParams();
        for (var k in body) {
            if (Object.prototype.hasOwnProperty.call(body, k)) { payload.append(k, body[k]); }
        }

        return fetch(CFG.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: payload.toString(),
            signal: ctrl ? ctrl.signal : undefined
        }).then(function (res) {
            if (timer) { clearTimeout(timer); }
            return res.text().then(function (text) {
                return { status: res.status, text: text };
            });
        }, function (err) {
            if (timer) { clearTimeout(timer); }
            var e = new Error(err && err.name === 'AbortError' ? 'timeout' : 'network');
            e.kind = (err && err.name === 'AbortError') ? 'timeout' : 'network';
            throw e;
        });
    }

    /* Was the request rejected because our (cached) nonce expired? */
    function nonceRejected(r) {
        return r.status === 403 || r.status === 400 ||
            (r.text && r.text.replace(/^\s+/, '').slice(0, 2) === '-1');
    }

    function refreshNonce() {
        return post({ action: CFG.refresh_action }, 10000).then(function (r) {
            var data;
            try { data = JSON.parse(r.text); } catch (e) { data = null; }
            if (data && data.success && data.data && data.data.nonce) {
                CFG.nonce = data.data.nonce;
                return true;
            }
            return false;
        }).catch(function () { return false; });
    }

    /* POST to admin-ajax, auto-healing one stale-nonce rejection. */
    function ajax(action, data, retried) {
        var body = mergeConfig({ action: action, nonce: CFG.nonce }, data || {});
        return post(body, 15000).then(function (r) {
            if (nonceRejected(r) && !retried) {
                return refreshNonce().then(function (ok) {
                    if (!ok) { return r; }
                    return ajax(action, data, true);
                });
            }
            return r;
        });
    }

    function parseJson(r) {
        try { return JSON.parse(r.text); } catch (e) { return null; }
    }

    /* ------------------------------------------------------------------ *
     * PRODUCT MODAL
     * ------------------------------------------------------------------ */

    function openModal(postId) {
        var modal = $('#ps-modal');
        var body = $('#ps-modal-body');
        if (!modal || !body) { return; }
        if (isVisible(modal)) { return; }   /* idempotent (touch + click can co-fire) */

        fadeIn(modal, 200);
        addClass(document.body, 'ps-modal-open');
        body.innerHTML = '<div class="ps-loader">' + psI18n('modal_loading', 'Loading...') + '</div>';

        ajax('ps_get_product_modal', { post_id: postId }).then(function (r) {
            /* PHP handler echoes raw HTML via wp_die(), not JSON */
            if (r.text && r.text.trim().length > 0 && !nonceRejected(r)) {
                body.innerHTML = r.text;
            } else {
                body.innerHTML = '<p>' + psI18n('modal_error', 'Error loading details.') + '</p>';
            }
        }).catch(function (err) {
            var msg = (err && err.kind === 'timeout')
                ? psI18n('timeout_error', 'Request timed out, please try again.')
                : psI18n('network_error', 'Network error, please try again.');
            body.innerHTML = '<p>' + msg + '</p>';
        });
    }

    function closeProductModal() {
        fadeOut($('#ps-modal'), 200);
        removeClass(document.body, 'ps-modal-open');
    }

    /* Card click → lightbox. Delegated so AJAX-appended cards work too. */
    on(document, 'click', '.ps-card', function (e, card) {
        if (e.target.closest('.ps-share-btn')) { return; }   /* share has its own handler */
        e.preventDefault();
        openModal(card.getAttribute('data-id'));
    });

    /* Keyboard accessibility: cards behave like buttons. */
    on(document, 'keydown', '.ps-card', function (e, card) {
        if (e.key === 'Enter' || e.key === ' ' || e.keyCode === 13 || e.keyCode === 32) {
            e.preventDefault();
            openModal(card.getAttribute('data-id'));
        }
    });

    /* iOS Safari fast-path: the first tap only triggers :hover, the click may
       never fire — open straight from touchend on a clean tap. */
    var psTouch = { x: 0, y: 0, t: 0 };
    document.addEventListener('touchstart', function (e) {
        var card = e.target && e.target.closest ? e.target.closest('.ps-card') : null;
        if (!card) { return; }
        var t = e.changedTouches[0];
        psTouch = { x: t.clientX, y: t.clientY, t: Date.now() };
    }, { passive: true });

    document.addEventListener('touchend', function (e) {
        var card = e.target && e.target.closest ? e.target.closest('.ps-card') : null;
        if (!card) { return; }
        if (e.target.closest('.ps-share-btn')) { return; }
        var t = e.changedTouches[0];
        var moved = Math.abs(t.clientX - psTouch.x) + Math.abs(t.clientY - psTouch.y);
        if (moved > 12 || Date.now() - psTouch.t > 600) { return; }   /* scroll / long-press */
        e.preventDefault();
        openModal(card.getAttribute('data-id'));
    }, false);

    on(document, 'click', '.ps-close', function (e) {
        e.preventDefault();
        closeProductModal();
    });

    /* Click on the dark backdrop (not inside the content box) closes. */
    on(document, 'click', '#ps-modal', function (e, modal) {
        if (e.target === modal) { closeProductModal(); }
    });

    /* ------------------------------------------------------------------ *
     * SEARCH (client side) + CATEGORY FILTER
     * ------------------------------------------------------------------ */

    var searchInput = $('#ps-search');
    if (searchInput) {
        searchInput.addEventListener('keyup', debounce(function () {
            var value = (searchInput.value || '').toLowerCase();
            $$('.ps-gallery-grid .ps-card').forEach(function (card) {
                var match = (card.textContent || '').toLowerCase().indexOf(value) > -1;
                card.style.display = match ? '' : 'none';
            });
            if (value.length > 0) {
                $$('.ps-filter-btn').forEach(function (b) { removeClass(b, 'active'); });
            }
        }, 300));
    }

    on(document, 'click', '.ps-filter-btn', function (e, btn) {
        e.preventDefault();
        var cat = btn.getAttribute('data-cat') || 'all';

        $$('.ps-filter-btn').forEach(function (b) { removeClass(b, 'active'); });
        addClass(btn, 'active');

        /* Keep the filter bar in view on desktop after filtering. */
        var filterBar = $('.ps-gallery-filters');
        if (filterBar && window.innerWidth >= 768) {
            var filterTop = filterBar.getBoundingClientRect().top + window.pageYOffset - 70;
            if (window.pageYOffset > filterTop) {
                window.scrollTo({ top: filterTop, behavior: 'smooth' });
            }
        }

        if (searchInput) { searchInput.value = ''; }

        var grid = $('.ps-gallery-grid');
        var wrap = $('#ps-load-more-wrap');
        var perPage = wrap ? (parseInt(wrap.getAttribute('data-per-page'), 10) || 12) : 12;
        var loadMoreText = psI18n('load_more', 'Load More');
        if (!grid) { return; }

        grid.innerHTML = '<div class="ps-loader" style="grid-column: 1 / -1; margin: 40px auto; text-align: center;">' +
            psI18n('loading', 'Loading...') + '</div>';
        if (wrap) { wrap.style.display = 'none'; }

        var baseCat = wrap ? (wrap.getAttribute('data-category') || 'all') : 'all';

        ajax('ps_load_more', {
            page: 1,
            per_page: perPage,
            category: (cat === 'all') ? baseCat : cat
        }).then(function (r) {
            var res = parseJson(r);
            if (res && res.success && res.data && res.data.html) {
                grid.innerHTML = res.data.html;
                if (wrap) {
                    var maxPages = parseInt(res.data.max_pages, 10) || 1;
                    wrap.setAttribute('data-page', '1');
                    wrap.setAttribute('data-max', maxPages);
                    var btn = $('.ps-load-more-btn', wrap);
                    if (maxPages > 1) {
                        wrap.style.display = '';
                        if (btn) {
                            removeClass(btn, 'loading');
                            btn.textContent = loadMoreText;
                            btn.style.display = '';
                        }
                    } else {
                        wrap.style.display = 'none';
                    }
                }
            } else {
                grid.innerHTML = '<p style="grid-column: 1 / -1; text-align: center;">' +
                    psI18n('no_results', 'No items found.') + '</p>';
            }
        }).catch(function () {
            grid.innerHTML = '<p style="grid-column: 1 / -1; text-align: center;">' +
                psI18n('error', 'Error loading products.') + '</p>';
        });
    });

    /* ------------------------------------------------------------------ *
     * HIDE THEME HEADER ON SCROLL (desktop only)
     * ------------------------------------------------------------------ */

    var headerHidden = false;
    var ticking = false;

    window.addEventListener('scroll', function () {
        if (ticking) { return; }
        ticking = true;
        window.requestAnimationFrame(function () {
            if (window.innerWidth < 768) {
                if (headerHidden) {
                    removeClass(document.body, 'ps-hide-theme-header');
                    headerHidden = false;
                }
                ticking = false;
                return;
            }
            var filterBar = $('.ps-gallery-filters');
            if (filterBar) {
                var filterTop = filterBar.getBoundingClientRect().top + window.pageYOffset;
                var trigger = filterTop - 50;
                if (window.pageYOffset > trigger) {
                    if (!headerHidden) {
                        addClass(document.body, 'ps-hide-theme-header');
                        headerHidden = true;
                    }
                } else if (headerHidden) {
                    removeClass(document.body, 'ps-hide-theme-header');
                    headerHidden = false;
                }
            }
            ticking = false;
        });
    }, { passive: true });

    /* ------------------------------------------------------------------ *
     * LOAD MORE
     * ------------------------------------------------------------------ */

    on(document, 'click', '#ps-load-more-btn, .ps-load-more-btn', function (e, btn) {
        e.preventDefault();
        if (hasClass(btn, 'loading')) { return; }

        var wrap = $('#ps-load-more-wrap');
        if (!wrap) { return; }
        var grid = $('.ps-gallery-grid');
        if (!grid) { return; }

        var currentPage = parseInt(wrap.getAttribute('data-page'), 10) || 1;
        var maxPages = parseInt(wrap.getAttribute('data-max'), 10) || 1;
        var perPage = parseInt(wrap.getAttribute('data-per-page'), 10) || 12;
        var nextPage = currentPage + 1;
        var loadMoreText = psI18n('load_more', 'Load More');

        addClass(btn, 'loading');
        btn.textContent = psI18n('loading', 'Loading...');

        var activeCat = $('.ps-filter-btn.active');
        var cat = activeCat ? activeCat.getAttribute('data-cat') : '';
        if (!cat || cat === 'all') { cat = wrap.getAttribute('data-category') || 'all'; }

        ajax('ps_load_more', {
            page: nextPage,
            per_page: perPage,
            category: cat
        }).then(function (r) {
            var res = parseJson(r);
            if (res && res.success && res.data && res.data.html) {
                grid.insertAdjacentHTML('beforeend', res.data.html);
                wrap.setAttribute('data-page', nextPage);
                if (nextPage >= maxPages) {
                    fadeOut(wrap, 300);
                } else {
                    removeClass(btn, 'loading');
                    btn.textContent = loadMoreText;
                }
            } else {
                fadeOut(wrap, 300);
            }
        }).catch(function () {
            removeClass(btn, 'loading');
            btn.textContent = loadMoreText;
        });
    });

    /* ------------------------------------------------------------------ *
     * SHARE SHEET
     * ------------------------------------------------------------------ */

    var currentShareData = { title: '', desc: '', url: '', img: '' };

    function openShareSheet(title, desc, url, img) {
        currentShareData = { title: title || '', desc: desc || '', url: url || '', img: img || '' };

        var t = $('#ps-share-preview-title');
        var d = $('#ps-share-preview-desc');
        var i = $('#ps-share-preview-img');
        if (t) { t.textContent = title || psI18n('untitled', 'Untitled'); }
        if (d) { d.textContent = desc || url || ''; }
        if (i) {
            if (img) { i.setAttribute('src', img); i.style.display = ''; }
            else { i.style.display = 'none'; }
        }

        addClass(document.body, 'ps-share-open');
        addClass($('#ps-share-sheet-overlay'), 'active');
    }

    function closeShareSheet() {
        removeClass($('#ps-share-sheet-overlay'), 'active');
        removeClass(document.body, 'ps-share-open');
    }

    function showToast(message) {
        var toast = $('#ps-toast');
        if (!toast) { return; }
        toast.textContent = message;
        addClass(toast, 'show');
        setTimeout(function () { removeClass(toast, 'show'); }, 2000);
    }

    on(document, 'click', '.ps-share-btn', function (e, btn) {
        e.preventDefault();
        e.stopPropagation();
        openShareSheet(
            btn.getAttribute('data-share-title'),
            btn.getAttribute('data-share-desc'),
            btn.getAttribute('data-share-url'),
            btn.getAttribute('data-share-img')
        );
    });

    on(document, 'click', '.ps-banner-share-btn', function (e, btn) {
        e.preventDefault();
        openShareSheet(
            btn.getAttribute('data-share-title'),
            btn.getAttribute('data-share-desc'),
            btn.getAttribute('data-share-url'),
            btn.getAttribute('data-share-img')
        );
    });

    on(document, 'click', '#ps-share-sheet-close', function (e) {
        e.preventDefault();
        closeShareSheet();
    });

    on(document, 'click', '#ps-share-sheet-overlay', function (e, overlay) {
        if (e.target === overlay) { closeShareSheet(); }
    });

    on(document, 'click', '#ps-share-whatsapp', function (e) {
        e.preventDefault();
        var text = currentShareData.title + '\n' + currentShareData.url;
        if (currentShareData.desc) {
            text = currentShareData.title + '\n' + currentShareData.desc + '\n' + currentShareData.url;
        }
        window.open('https://api.whatsapp.com/send?text=' + encodeURIComponent(text), '_blank');
        closeShareSheet();
    });

    on(document, 'click', '#ps-share-wechat', function (e) {
        e.preventDefault();
        closeShareSheet();
        psOpenWeChatQR(currentShareData.url);
    });

    on(document, 'click', '#ps-share-copy', function (e) {
        e.preventDefault();
        psCopyToClipboard(currentShareData.url);
        closeShareSheet();
        showToast(psI18n('link_copied', 'Link copied!'));
    });

    /* ------------------------------------------------------------------ *
     * QR MODAL
     * ------------------------------------------------------------------ */

    on(document, 'click', '#ps-qr-close', function (e) {
        e.preventDefault();
        removeClass($('#ps-qr-overlay'), 'active');
        removeClass(document.body, 'ps-modal-open');
    });

    on(document, 'click', '#ps-qr-overlay', function (e, overlay) {
        if (e.target === overlay) {
            removeClass(overlay, 'active');
            removeClass(document.body, 'ps-modal-open');
        }
    });

    on(document, 'click', '#ps-qr-copy-btn', function (e) {
        e.preventDefault();
        var input = $('#ps-qr-url-input');
        psCopyToClipboard(input ? input.value : '');
        showToast(psI18n('link_copied', 'Link copied!'));
    });

    /* ------------------------------------------------------------------ *
     * KEYBOARD (Esc closes topmost layer)
     * ------------------------------------------------------------------ */

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' && e.keyCode !== 27) { return; }
        if (isVisible($('#ps-modal'))) { closeProductModal(); return; }
        if (hasClass($('#ps-qr-overlay'), 'active')) {
            removeClass($('#ps-qr-overlay'), 'active');
            removeClass(document.body, 'ps-modal-open');
            return;
        }
        if (hasClass($('#ps-share-sheet-overlay'), 'active')) { closeShareSheet(); }
    });

    /* ------------------------------------------------------------------ *
     * CLIPBOARD
     * ------------------------------------------------------------------ */

    function psCopyToClipboard(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).catch(function () { psFallbackCopy(text); });
        } else {
            psFallbackCopy(text);
        }
    }

    function psFallbackCopy(text) {
        var ta = document.createElement('textarea');   /* textarea: iOS-safe */
        ta.style.cssText = 'position:fixed;opacity:0;left:-9999px;';
        document.body.appendChild(ta);
        ta.value = text;
        ta.select();
        try { document.execCommand('copy'); } catch (err) { /* noop */ }
        document.body.removeChild(ta);
    }

    /* ------------------------------------------------------------------ *
     * GLOBAL FUNCTIONS (called from inline onclick in the modal markup)
     * ------------------------------------------------------------------ */

    window.psShareWhatsApp = function (title, url) {
        window.open('https://api.whatsapp.com/send?text=' +
            encodeURIComponent(title + '\n' + url), '_blank');
    };

    window.psOpenWeChatQR = function (url) {
        var img = $('#ps-qr-image');
        var existingError = $('#ps-qr-error');
        if (existingError) { existingError.style.display = 'none'; }

        if (img) {
            img.style.display = '';
            img.onerror = function () {
                img.style.display = 'none';
                var errEl = $('#ps-qr-error');
                if (!errEl) {
                    var errText = (CFG.i18n && CFG.i18n.qr_error)
                        ? CFG.i18n.qr_error
                        : 'QR code failed to load. Please copy the link below.';
                    var p = document.createElement('p');
                    p.id = 'ps-qr-error';
                    p.setAttribute('style', 'color:#999;font-size:13px;padding:20px;');
                    p.textContent = errText;
                    if (img.parentNode) { img.parentNode.insertBefore(p, img.nextSibling); }
                } else {
                    errEl.style.display = '';
                }
            };
            img.setAttribute('src', 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' +
                encodeURIComponent(url));
        }

        var input = $('#ps-qr-url-input');
        if (input) { input.value = url; }
        addClass($('#ps-qr-overlay'), 'active');
        addClass(document.body, 'ps-modal-open');
    };

    /* Mark the container as initialised — used by the inline bootstrap watchdog. */
    var container = $('.ps-gallery-container') || document.body;
    container.setAttribute('data-ps-ready', '1');

}());
