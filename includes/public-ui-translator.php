<?php
// Offline display-only localization for public templates that still contain English.
$publicUiLanguage = current_language();
if (!in_array($publicUiLanguage, ['ta', 'hi', 'ml'], true)) {
    return;
}
$publicUiData = [];
foreach (['public.json', 'public-ui-overlay.json', 'submission-source.json'] as $catalogFile) {
    $catalogPath = __DIR__ . '/../languages/' . $catalogFile;
    if (!is_readable($catalogPath)) continue;
    $catalog = json_decode(file_get_contents($catalogPath), true);
    if (is_array($catalog[$publicUiLanguage] ?? null)) {
        $publicUiData = array_replace($publicUiData, $catalog[$publicUiLanguage]);
    }
}
$publicUiJson = json_encode((object)$publicUiData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<script id="offline-public-ui-translator">
(() => {
    'use strict';
    const dictionary = <?= $publicUiJson ?: '{}' ?>;
    const has = key => Object.prototype.hasOwnProperty.call(dictionary, key);
    const normalize = text => text.trim().replace(/\s+/g, ' ');
    const folded = new Map();
    Object.keys(dictionary).forEach(key => {
        const lower = normalize(key).toLowerCase();
        const value = dictionary[key];
        if (typeof value !== 'string') return;
        if (!folded.has(lower)) folded.set(lower, value);
        else if (folded.get(lower) !== value) folded.set(lower, null);
    });
    function lookup(text) {
        const key = normalize(text);
        const val = has(key) ? dictionary[key] : folded.get(key.toLowerCase());
        return typeof val === 'string' ? val : null;
    }
    function translate(text) {
        if (!text || !text.trim()) return text;
        const key = normalize(text);
        let value = lookup(key);
        if (value === null) {
            const suffix = key.match(/^(.+?)(\s*[:*])$/);
            if (suffix) {
                const base = lookup(suffix[1]);
                if (base !== null) value = base + suffix[2];
            }
        }
        if (value === null) return text;
        return text.match(/^\s*/)[0] + value + text.match(/\s*$/)[0];
    }
    const page = location.pathname.split('/').pop() || 'index.php';
    const safeTables = new Set(['escalation-period.php', 'grievance-contacts.php', 'department-contacts.php']);
    const skip = 'script,style,template,noscript,textarea,[contenteditable],[translate="no"],#public-language,[data-no-translate]';
    const selectors = [
        'h1','h2','h3','h4','h5','h6','label','legend','button','th','dt',
        '.page-banner p','.tracking-or','.side-service-title','.side-service-item strong',
        '.side-service-item small','.quick-service-link strong','.quick-service-link small',
        '.form-text','.invalid-feedback','.valid-feedback','.modal-body li',
        '.neo-hero p','.neo-hero a','.neo-hero small','.neo-hero strong',
        '.public-header .nav-link','.public-header .dropdown-item',
        '[data-otp-state]','#locality-help','#complaint-category-help'
    ].join(',');
    function eligible(node) {
        return node && !node.closest(skip) && !node.closest('.scd-description, .scd-remark, .feedback-text, [data-citizen-content]');
    }
    function localizeText(root) {
        if (!eligible(root)) return;
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
            if (!eligible(node.parentElement)) continue;
            const next = translate(node.nodeValue);
            if (next !== node.nodeValue) node.nodeValue = next;
        }
    }
    function optionLabel(opt) {
        if (!eligible(opt) || !opt.hasAttribute('value')) return;
        const original = opt.textContent.trim();
        let translated = lookup(original);
        if (translated === null) {
            const m = original.match(/^(.+?)\s*\((\d+)\s+days?\)$/i);
            if (m) {
                const name = lookup(m[1]);
                if (name !== null) translated = name + ' (' + m[2] + ' ' + (lookup('days') || 'days') + ')';
            }
        }
        // label changes visible native option text, not submitted value or original textContent.
        if (translated !== null && opt.label !== translated) opt.label = translated;
    }
    function localizeGps(root) {
        if (!eligible(root)) return;
        const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
            if (!eligible(node.parentElement)) continue;
            let next = node.nodeValue;
            for (const phrase of ['GPS Location Captured:', 'Directly matched to', 'Capturing GPS...']) {
                const value = lookup(phrase);
                if (value && next.trimStart().startsWith(phrase)) {
                    const offset = next.indexOf(phrase);
                    next = next.slice(0,offset) + value + next.slice(offset + phrase.length);
                    break;
                }
            }
            if (node.nodeValue !== next) node.nodeValue = next;
        }
    }
    function scan() {
        const body = document.body;
        if (!body || !body.classList.contains('public-body')) return;
        body.querySelectorAll(selectors).forEach(localizeText);
        body.querySelectorAll('input[placeholder],textarea[placeholder],button[title],button[aria-label]').forEach(el => {
            if (!eligible(el) && el.tagName !== 'TEXTAREA') return;
            if (el.closest('[translate="no"],[data-no-translate],[contenteditable]')) return;
            for (const attr of ['placeholder','title','aria-label']) {
                const current = el.getAttribute(attr);
                if (current === null) continue;
                const next = translate(current);
                if (next !== current) el.setAttribute(attr,next);
            }
        });
        body.querySelectorAll('select[name="department_id"] option,select[name="complaint_category_id"] option,select[name="category_id"] option,select[name="source"] option,select[name="submission_source"] option').forEach(optionLabel);
        if (safeTables.has(page)) {
            body.querySelectorAll('table tbody tr').forEach(row => {
                const columns = page === 'escalation-period.php' ? [1,2] : page === 'grievance-contacts.php' ? [0,1] : [];
                columns.forEach(i => { if (row.cells[i]) localizeText(row.cells[i]); });
            });
        }
        if (page === 'new-complaint.php') {
            const gps = document.getElementById('complaint-location-status');
            if (gps) localizeGps(gps);
        }
    }
    function start() {
        if (!document.body || !document.body.classList.contains('public-body')) return;
        scan();
        let queued = false;
        const observer = new MutationObserver(() => {
            if (queued) return;
            queued = true;
            requestAnimationFrame(() => {
                queued = false;
                observer.disconnect();
                try { scan(); } finally { observer.observe(document.body,{subtree:true,childList:true,characterData:true}); }
            });
        });
        observer.observe(document.body,{subtree:true,childList:true,characterData:true});
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true});
    else start();
})();
</script>
