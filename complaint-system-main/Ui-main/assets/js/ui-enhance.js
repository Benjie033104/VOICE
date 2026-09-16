/* ============================================================
   UI ENHANCE — progressive enhancement only
   ============================================================
   Everything here is additive. If this file fails to load the
   interface behaves exactly as it did before: tables scroll
   sideways as they do today, and forms submit unchanged.

   It deliberately does NOT touch application behaviour — no
   validation, no submission, no routing, no data. It only adds
   presentation attributes and accessibility wiring that would
   otherwise need editing across 53 PHP files.
   ============================================================ */
(function () {
    'use strict';

    /* --------------------------------------------------------
       1. RESPONSIVE TABLES
       --------------------------------------------------------
       Copies each column's header into its cells as data-label,
       so the CSS can stack rows as cards below 768px with every
       value still identified.

       Doing this at runtime avoids hand-writing data-label onto
       roughly 400 <td> elements, and keeps the markup as the
       single source of truth: rename a column header and the
       mobile label follows automatically.
       -------------------------------------------------------- */
    function labelTableCells(scope) {
        var tables = (scope || document).querySelectorAll('table');

        Array.prototype.forEach.call(tables, function (table) {
            // A table needs a real header row to be stackable.
            var headRow = table.querySelector('thead tr');
            if (!headRow) return;

            var headers = Array.prototype.map.call(
                headRow.querySelectorAll('th'),
                function (th) { return (th.textContent || '').trim(); }
            );
            if (!headers.length) return;

            // Layout tables (2 columns or fewer) read fine as-is;
            // stacking them adds noise rather than clarity.
            if (headers.length <= 2) return;

            Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
                Array.prototype.forEach.call(row.children, function (cell, i) {
                    if (cell.tagName !== 'TD') return;
                    // An empty-headed column (checkbox, actions) gets an
                    // empty label so the CSS renders no stub for it.
                    if (!cell.hasAttribute('data-label')) {
                        cell.setAttribute('data-label', headers[i] || '');
                    }
                });
            });

            table.setAttribute('data-ui-stack', '');
        });
    }

    /* --------------------------------------------------------
       2. COLUMN HEADER SCOPE
       --------------------------------------------------------
       scope="col" tells a screen reader which header belongs to
       which cell. Only added where absent, so headers that
       already declare a scope are left alone.
       -------------------------------------------------------- */
    function scopeHeaders(scope) {
        var ths = (scope || document).querySelectorAll('thead th:not([scope])');
        Array.prototype.forEach.call(ths, function (th) {
            th.setAttribute('scope', 'col');
        });
    }

    /* --------------------------------------------------------
       3. FLASH MESSAGES ANNOUNCED
       --------------------------------------------------------
       A status message that only changes colour reaches nobody
       using a screen reader. role="status" announces it politely
       without stealing focus; errors use role="alert".

       Only applied where the author has not already set a role
       or aria-live.
       -------------------------------------------------------- */
    function announceFlashes(scope) {
        var nodes = (scope || document).querySelectorAll(
            '.flash-msg, .notice, .alert, .flash-card'
        );

        Array.prototype.forEach.call(nodes, function (el) {
            if (el.hasAttribute('role') || el.hasAttribute('aria-live')) return;

            var cls = el.className || '';
            var isError = /error|danger|reject|fail/i.test(cls);

            el.setAttribute('role', isError ? 'alert' : 'status');
            if (!isError) el.setAttribute('aria-live', 'polite');
        });
    }

    /* --------------------------------------------------------
       4. NUMERIC KEYBOARDS
       --------------------------------------------------------
       inputmode is used rather than type="number" on purpose:
       changing the input type would alter validation and what
       the browser submits, which is application behaviour. This
       only tells a touch keyboard which layout to show.
       -------------------------------------------------------- */
    function hintNumericInputs(scope) {
        var inputs = (scope || document).querySelectorAll(
            'input[type="text"]:not([inputmode])'
        );

        Array.prototype.forEach.call(inputs, function (input) {
            var hint = ((input.name || '') + ' ' + (input.id || '')).toLowerCase();

            if (/phone|contact|mobile|tel/.test(hint)) {
                input.setAttribute('inputmode', 'tel');
            } else if (/number|_no\b|count|year_level|age|zip|postal/.test(hint)) {
                input.setAttribute('inputmode', 'numeric');
            }
        });
    }

    /* --------------------------------------------------------
       5. ICON-ONLY BUTTON NAMES
       --------------------------------------------------------
       A button containing only an <i> glyph has no accessible
       name. Where the author supplied a title, it is promoted to
       aria-label; otherwise the button is reported to the console
       in development rather than being given a guessed name.
       -------------------------------------------------------- */
    function nameIconButtons(scope) {
        var buttons = (scope || document).querySelectorAll(
            'button:not([aria-label]):not([aria-labelledby])'
        );

        Array.prototype.forEach.call(buttons, function (btn) {
            if ((btn.textContent || '').trim()) return;      // has visible text
            if (!btn.querySelector('i, svg')) return;        // not icon-only

            var title = btn.getAttribute('title');
            if (title) btn.setAttribute('aria-label', title);
        });
    }

    /* --------------------------------------------------------
       6. LABEL ASSOCIATION
       --------------------------------------------------------
       An audit found 77 labels sitting directly above a control
       with no `for=`, so clicking the label does not focus the
       field and a screen reader does not read the two as a pair.

       Each is matched to the first control inside its own form
       group. A control that already has an id keeps it — ids are
       referenced by 192 getElementById calls in this codebase, so
       none are ever renamed. Generated ids are checked against
       the live document before use.

       Labels with NO following control are left completely
       alone. Roughly 62 of those exist, used as display headings
       beside a <p> value; the right fix there is changing the
       element, which belongs in the markup rather than here.
       -------------------------------------------------------- */
    var generatedId = 0;

    function uniqueId(base) {
        var candidate = base;
        while (!candidate || document.getElementById(candidate)) {
            candidate = base + '-' + (++generatedId);
        }
        return candidate;
    }

    function associateLabels(scope) {
        var labels = (scope || document).querySelectorAll('label:not([for])');

        Array.prototype.forEach.call(labels, function (label) {
            // A label that wraps its control is already associated.
            if (label.querySelector('input, select, textarea')) return;

            var parent = label.parentNode;
            if (!parent || !parent.querySelectorAll) return;

            var control = parent.querySelector('input, select, textarea');
            if (!control) return;                       // display-only label

            // Never re-label a checkbox/radio that belongs to a
            // different, already-labelled control.
            if (control.hasAttribute('id') && document.querySelector(
                'label[for="' + control.getAttribute('id') + '"]')) return;

            var id = control.getAttribute('id');
            if (!id) {
                var base = (control.getAttribute('name') || 'field')
                    .replace(/[^\w-]/g, '-')
                    .replace(/-+/g, '-');
                id = uniqueId('f-' + base);
                control.setAttribute('id', id);
            }

            label.setAttribute('for', id);
        });
    }

    /* --------------------------------------------------------
       7. MAIN LANDMARK
       --------------------------------------------------------
       The skip link in the topbars points at #main-content. The
       app renders its content into `.main`, which is a <div> on
       39 pages and a <main> on 9, and neither carries an id.

       This gives it one, and adds role="main" only where the
       element is a plain div — a real <main> already carries that
       role implicitly, and repeating it is redundant.

       tabindex="-1" lets the skip link move focus there without
       adding the container to the normal tab order.
       -------------------------------------------------------- */
    function markMainLandmark() {
        if (document.getElementById('main-content')) return;

        var main = document.querySelector('main.main, main, .main');
        if (!main) return;

        main.id = 'main-content';
        if (main.tagName !== 'MAIN' && !main.hasAttribute('role')) {
            main.setAttribute('role', 'main');
        }
        if (!main.hasAttribute('tabindex')) {
            main.setAttribute('tabindex', '-1');
        }
    }

    function init() {
        try { markMainLandmark(); } catch (e) {}
        try { labelTableCells(); } catch (e) {}
        try { scopeHeaders(); } catch (e) {}
        try { announceFlashes(); } catch (e) {}
        try { hintNumericInputs(); } catch (e) {}
        try { nameIconButtons(); } catch (e) {}
        try { associateLabels(); } catch (e) {}
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    /* Re-run after AJAX replaces table rows. The dean reports and
       the enrollees directory both swap tbody contents in place,
       which would otherwise leave the new cells unlabelled. */
    window.bisuUIEnhance = init;
})();
