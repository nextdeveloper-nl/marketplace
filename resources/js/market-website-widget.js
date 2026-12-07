/*
 * Marketplace website widget (leo4#1480).
 *
 * Shows a market's published products on any website:
 *
 *   <div id="market-products"></div>
 *   <script src="https://.../public/marketplace/website/<key>/widget.js" data-target="#market-products" async></script>
 *
 * Options (data- attributes on the script tag):
 *   data-target    CSS selector of the element to render into. Default: a new element right after the script.
 *   data-limit     How many products to show (1-100). Default 24.
 *   data-columns   Columns on wide screens (1-6). Default 4.
 *   data-buy-text  Label of the product link. Default "View".
 *
 * The key is read from the script's own address, so the same file serves every market. The products are rendered
 * inside a shadow root, so the website's styles and the widget's styles do not affect each other. Only text and
 * http(s) addresses from the API are written to the page.
 */
(function () {
    'use strict';

    var script = document.currentScript;

    if (!script || !script.src) {
        return;
    }

    var base = script.src.split('?')[0].replace(/\/widget\.js$/, '');
    var data = script.dataset || {};

    function intOption(value, min, max, fallback) {
        var number = parseInt(value, 10);

        return isNaN(number) ? fallback : Math.max(min, Math.min(max, number));
    }

    var limit = intOption(data.limit, 1, 100, 24);
    var columns = intOption(data.columns, 1, 6, 4);
    var buyText = data.buyText || 'View';

    function safeUrl(value) {
        if (typeof value !== 'string') {
            return null;
        }

        try {
            var url = new URL(value, window.location.href);

            return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
        } catch (e) {
            return null;
        }
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }

        return node;
    }

    function formatPrice(price) {
        if (!price || price.amount === null || price.amount === undefined) {
            return '';
        }

        var amount = Number(price.amount);

        if (price.currency) {
            try {
                return new Intl.NumberFormat(document.documentElement.lang || undefined, {
                    style: 'currency',
                    currency: price.currency
                }).format(amount);
            } catch (e) {
                return amount.toFixed(2) + ' ' + price.currency;
            }
        }

        return amount.toFixed(2);
    }

    function host() {
        if (data.target) {
            var target = document.querySelector(data.target);

            if (target) {
                return target;
            }
        }

        var div = document.createElement('div');
        script.parentNode.insertBefore(div, script.nextSibling);

        return div;
    }

    var container = host();
    var root = container.attachShadow ? container.attachShadow({ mode: 'open' }) : container;

    var style = el('style');
    style.textContent =
        ':host{display:block}' +
        '.mw-grid{display:grid;gap:16px;grid-template-columns:repeat(' + columns + ',minmax(0,1fr));font-family:inherit;color:inherit}' +
        '@media (max-width:900px){.mw-grid{grid-template-columns:repeat(' + Math.min(columns, 2) + ',minmax(0,1fr))}}' +
        '@media (max-width:520px){.mw-grid{grid-template-columns:minmax(0,1fr)}}' +
        '.mw-card{display:flex;flex-direction:column;border:1px solid rgba(0,0,0,.1);border-radius:8px;overflow:hidden;background:#fff}' +
        '.mw-img{aspect-ratio:1/1;width:100%;object-fit:cover;background:#f4f4f5}' +
        '.mw-body{display:flex;flex-direction:column;gap:6px;padding:12px;flex:1}' +
        '.mw-name{font-weight:600;font-size:15px;line-height:1.3;margin:0}' +
        '.mw-price{font-size:15px}' +
        '.mw-stock{font-size:12px;color:#16a34a}.mw-stock.mw-out{color:#b91c1c}' +
        '.mw-link{margin-top:auto;display:inline-block;text-align:center;padding:8px 12px;border-radius:6px;background:#111827;color:#fff;text-decoration:none;font-size:14px}' +
        '.mw-empty{padding:16px;color:#6b7280}';
    root.appendChild(style);

    var grid = el('div', 'mw-grid');
    root.appendChild(grid);

    function render(products) {
        if (!products.length) {
            root.appendChild(el('div', 'mw-empty', 'No products yet.'));

            return;
        }

        products.forEach(function (product) {
            var card = el('div', 'mw-card');
            var image = safeUrl(product.image);

            if (image) {
                var img = el('img', 'mw-img');
                img.src = image;
                img.alt = product.name || '';
                img.loading = 'lazy';
                card.appendChild(img);
            }

            var body = el('div', 'mw-body');
            body.appendChild(el('p', 'mw-name', product.name));

            var price = formatPrice(product.starting_price);

            if (price) {
                body.appendChild(el('div', 'mw-price', price));
            }

            body.appendChild(el('div', 'mw-stock' + (product.in_stock ? '' : ' mw-out'), product.in_stock ? 'In stock' : 'Out of stock'));

            var link = safeUrl(product.url);

            if (link) {
                var a = el('a', 'mw-link', buyText);
                a.href = link;
                body.appendChild(a);
            }

            card.appendChild(body);
            grid.appendChild(card);
        });
    }

    fetch(base + '/products?per_page=' + limit, { credentials: 'omit' })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            return response.json();
        })
        .then(function (payload) {
            render((payload && payload.data) || []);
        })
        .catch(function (error) {
            if (window.console) {
                window.console.warn('[marketplace widget] products could not be loaded:', error);
            }
        });
})();
