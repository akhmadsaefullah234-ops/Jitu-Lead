{{-- The address parts of store.partials.address-fields: read, fill back in (saved addresses), and the region dropdowns. --}}
<script>
window.TokoAlamat = function (form, REGIONS, onChange) {
    var chain = ['provinsi', 'kota', 'kecamatan', 'kelurahan'], codes = {};
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function sel(l) { return form.querySelector('[data-region="' + l + '"]'); }
    function changed() { if (onChange) onChange(); }
    function values() {
        var a = {};
        form.querySelectorAll('[data-part]').forEach(function (el) { if (el.value.trim() !== '') a[el.dataset.part] = el.value.trim(); });
        if (REGIONS) { form.querySelectorAll('[data-region]').forEach(function (el) { if (el.value) a[el.dataset.region] = el.value; }); }
        return a;
    }
    function postal() {
        var k = sel('kelurahan'), box = form.querySelector('[data-postal]');
        if (k && box) box.hidden = !k.value || (codes[k.value] || '') !== '';
    }
    // Fills one dropdown from /wilayah, emptying the ones below it; picks `want` when it is in the list.
    function load(level, parent, want) {
        var el = sel(level);
        if (!el) return Promise.resolve();
        chain.slice(chain.indexOf(level)).forEach(function (l) { var s = sel(l); if (s) { s.innerHTML = '<option value="">Pilih</option>'; s.disabled = true; } });
        if (level !== 'provinsi' && !parent) return Promise.resolve();
        return fetch('/wilayah' + (parent ? '/' + parent : ''), { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
            el.innerHTML = '<option value="">Pilih</option>' + j.items.map(function (i) { codes[i[0]] = i[2] || ''; return '<option value="' + esc(i[0]) + '">' + esc(i[1]) + '</option>'; }).join('');
            el.disabled = false;
            if (want && j.items.some(function (i) { return String(i[0]) === String(want); })) el.value = want;
        });
    }
    // Puts a saved address back in the form (dropdowns one level after the other).
    function set(a) {
        a = a || {};
        form.querySelectorAll('[data-part]').forEach(function (el) { el.value = a[el.dataset.part] || ''; el.classList.remove('bad'); });
        if (!REGIONS) { changed(); return Promise.resolve(); }
        var p = load('provinsi', null, a.provinsi);
        chain.slice(1).forEach(function (l, i) { p = p.then(function () { var parent = sel(chain[i]).value; return parent ? load(l, parent, a[l] || null) : null; }); });
        return p.then(function () { postal(); changed(); });
    }
    if (REGIONS) {
        chain.forEach(function (l, i) {
            sel(l).addEventListener('change', function (e) {
                var next = chain[i + 1] ? load(chain[i + 1], e.target.value, null) : Promise.resolve();
                if (l === 'kelurahan') postal();
                next.then(changed);
            });
        });
    }
    form.querySelectorAll('[data-part]').forEach(function (el) { el.addEventListener('input', changed); });
    return { values: values, set: set, start: function (a) { return REGIONS || a ? set(a) : Promise.resolve(); } };
};
</script>
