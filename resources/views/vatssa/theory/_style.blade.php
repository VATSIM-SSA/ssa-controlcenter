{{-- VATSSA theory stage: shared styles. Included once per page by the theory views (the same pattern as vatssa.discord._style). Colours follow the theme through Bootstrap's variables, so light and dark both work. --}}
@once
<style>
    .vt-pill { display: inline-flex; align-items: center; gap: .35rem; padding: .2rem .6rem; border-radius: 999px; font-size: .78rem; font-weight: 600; line-height: 1.3; white-space: nowrap; border: 1px solid transparent; }
    .vt-pill i { font-size: .75em; }
    .vt-pill.passed { color: #1f9d55; background: color-mix(in srgb, #1f9d55 14%, transparent); border-color: color-mix(in srgb, #1f9d55 35%, transparent); }
    .vt-pill.overridden { color: #0197b0; background: color-mix(in srgb, #0197b0 14%, transparent); border-color: color-mix(in srgb, #0197b0 35%, transparent); }
    .vt-pill.not_required { color: var(--bs-secondary-color); background: color-mix(in srgb, var(--bs-secondary-color) 12%, transparent); border-color: color-mix(in srgb, var(--bs-secondary-color) 30%, transparent); }
    .vt-pill.not_passed, .vt-pill.warn { color: #c98a00; background: color-mix(in srgb, #e0a800 14%, transparent); border-color: color-mix(in srgb, #e0a800 40%, transparent); }
    .vt-pill.danger { color: #d64545; background: color-mix(in srgb, #d64545 13%, transparent); border-color: color-mix(in srgb, #d64545 35%, transparent); }
    .vt-pill.muted { color: var(--bs-secondary-color); background: transparent; border-color: color-mix(in srgb, var(--bs-secondary-color) 30%, transparent); }

    .vt-kv { display: grid; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); gap: .85rem 1.25rem; margin: 0; }
    .vt-kv dt { font-size: .72rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; color: var(--bs-secondary-color); margin-bottom: .15rem; }
    .vt-kv dd { margin: 0; font-size: .9rem; }
    .vt-kv dd small { color: var(--bs-secondary-color); }

    .vt-section-title { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin: 1.25rem 0 .5rem; font-size: .8rem; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-section-title:first-child { margin-top: 0; }

    .vt-dots { display: inline-flex; gap: .25rem; vertical-align: middle; }
    .vt-dot { width: .7rem; height: .7rem; border-radius: 50%; border: 2px solid color-mix(in srgb, var(--bs-secondary-color) 55%, transparent); }
    .vt-dot.pass { background: #1f9d55; border-color: #1f9d55; }
    .vt-dot.fail { background: #d64545; border-color: #d64545; }
    .vt-dot.pending { background: #e0a800; border-color: #e0a800; }

    .vt-bar { position: relative; height: .4rem; min-width: 4rem; border-radius: 999px; background: color-mix(in srgb, var(--bs-secondary-color) 20%, transparent); overflow: hidden; }
    .vt-bar > span { position: absolute; inset: 0 auto 0 0; border-radius: inherit; background: #0197b0; }
    .vt-bar.good > span { background: #1f9d55; }
    .vt-bar.bad > span { background: #d64545; }

    .vt-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
    .vt-stat { padding: 1rem 1.1rem; border-radius: .6rem; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .075); }
    .vt-stat .label { font-size: .75rem; font-weight: 600; color: var(--bs-secondary-color); text-transform: uppercase; letter-spacing: .03em; }
    .vt-stat .value { font-size: 1.75rem; font-weight: 700; line-height: 1.2; margin-top: .2rem; }
    .vt-stat .hint { font-size: .78rem; color: var(--bs-secondary-color); }
    .vt-stat.accent { border-left: 4px solid #0197b0; }
    .vt-stat.warn { border-left: 4px solid #e0a800; }
    .vt-stat.danger { border-left: 4px solid #d64545; }
    .vt-stat.good { border-left: 4px solid #1f9d55; }

    .vt-filters { display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; }
    .vt-filters .btn { border-radius: 999px; padding: .2rem .75rem; font-size: .82rem; }
    .vt-filters .btn .count { margin-left: .35rem; opacity: .7; }

    .vt-menu { min-width: 19rem; padding: .35rem; }
    .vt-menu .dropdown-header { font-size: .7rem; letter-spacing: .04em; text-transform: uppercase; }
    .vt-menu .dropdown-item { display: flex; gap: .7rem; align-items: flex-start; border-radius: .4rem; padding: .45rem .6rem; white-space: normal; }
    .vt-menu .dropdown-item i { width: 1rem; margin-top: .2rem; text-align: center; opacity: .8; }
    .vt-menu .dropdown-item .desc { display: block; font-size: .75rem; color: var(--bs-secondary-color); }
    .vt-menu .dropdown-item.text-danger .desc { color: inherit; opacity: .75; }

    .vt-modal .modal-header { border-bottom: 0; padding-bottom: .25rem; }
    .vt-modal .modal-title { display: flex; gap: .6rem; align-items: center; font-weight: 700; }
    .vt-modal .modal-title .icon { display: inline-flex; align-items: center; justify-content: center; width: 2.2rem; height: 2.2rem; border-radius: 50%; font-size: 1rem; background: color-mix(in srgb, var(--vt-tone, #0197b0) 16%, transparent); color: var(--vt-tone, #0197b0); }
    .vt-modal .modal-desc { color: var(--bs-secondary-color); font-size: .9rem; }
    .vt-modal .modal-footer { border-top: 0; }
    .vt-modal .current { padding: .55rem .75rem; border-radius: .45rem; background: color-mix(in srgb, var(--bs-secondary-color) 9%, transparent); font-size: .85rem; }

    .vt-steps { display: flex; list-style: none; margin: 0 0 1.25rem; padding: 0; counter-reset: step; }
    .vt-steps li { flex: 1; position: relative; text-align: center; font-size: .78rem; color: var(--bs-secondary-color); }
    .vt-steps li::before { counter-increment: step; content: counter(step); display: flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; margin: 0 auto .4rem; border-radius: 50%; font-weight: 700; background: var(--bs-body-bg); border: 2px solid color-mix(in srgb, var(--bs-secondary-color) 40%, transparent); position: relative; z-index: 1; }
    .vt-steps li::after { content: ""; position: absolute; top: 1rem; left: calc(-50% + 1rem); right: calc(50% + 1rem); height: 2px; background: color-mix(in srgb, var(--bs-secondary-color) 30%, transparent); }
    .vt-steps li:first-child::after { display: none; }
    .vt-steps li.done::before { content: "\2713"; background: #1f9d55; border-color: #1f9d55; color: #fff; }
    .vt-steps li.done::after, .vt-steps li.current::after { background: #1f9d55; }
    .vt-steps li.current { color: var(--bs-body-color); font-weight: 700; }
    .vt-steps li.current::before { border-color: #0197b0; color: #0197b0; box-shadow: 0 0 0 4px color-mix(in srgb, #0197b0 20%, transparent); }

    .vt-callout { display: flex; gap: .9rem; padding: .9rem 1rem; border-radius: .55rem; border: 1px solid color-mix(in srgb, #0197b0 35%, transparent); background: color-mix(in srgb, #0197b0 8%, transparent); }
    .vt-callout > i { font-size: 1.2rem; color: #0197b0; margin-top: .15rem; }
    .vt-callout.warn { border-color: color-mix(in srgb, #e0a800 40%, transparent); background: color-mix(in srgb, #e0a800 9%, transparent); }
    .vt-callout.warn > i { color: #c98a00; }
    .vt-callout.danger { border-color: color-mix(in srgb, #d64545 35%, transparent); background: color-mix(in srgb, #d64545 8%, transparent); }
    .vt-callout.danger > i { color: #d64545; }
    .vt-callout.muted { background: transparent; }
    .vt-callout.muted > i { color: var(--bs-secondary-color); }

    .vt-mail { display: flex; gap: .65rem; align-items: flex-start; padding: .5rem 0; border-top: 1px solid var(--bs-border-color); font-size: .85rem; }
    .vt-mail:first-child { border-top: 0; }
    .vt-mail > i { margin-top: .2rem; color: var(--bs-secondary-color); }
    .vt-mail summary { cursor: pointer; list-style: none; }
    .vt-mail summary::-webkit-details-marker { display: none; }
    .vt-mail .when { font-size: .75rem; color: var(--bs-secondary-color); }
    .vt-mail .body { margin-top: .4rem; padding: .6rem .75rem; border-radius: .4rem; white-space: pre-wrap; background: color-mix(in srgb, var(--bs-secondary-color) 8%, transparent); }

    .vt-table td, .vt-table th { vertical-align: middle; padding-top: .55rem; padding-bottom: .55rem; }
    .vt-table th { font-size: .75rem; text-transform: uppercase; letter-spacing: .03em; }
    .vt-muted { color: var(--bs-secondary-color); }
    .vt-chip { display: inline-flex; align-items: center; padding: .1rem .5rem; margin: 0 .3rem .3rem 0; border-radius: 4px; font-family: var(--bs-font-monospace); font-size: .78rem; cursor: pointer; border: 1px solid color-mix(in srgb, currentColor 25%, transparent); background: transparent; color: inherit; }
    .vt-chip:hover { border-color: #0197b0; color: #0197b0; }
    .vt-preview { padding: 1rem 1.1rem; border-radius: .5rem; border: 1px dashed var(--bs-border-color); font-size: .9rem; }
    .vt-preview p:last-child { margin-bottom: 0; }
    @media (min-width: 992px) { .vt-sticky { position: sticky; top: 1rem; } }
    /* Pipeline tabs (Open requests, Theory list, Requests history) */
    /* Training page on a phone or narrow screen (4 Dec): the two columns melt into one list: Training reports,
       then the Timeline, then everything else in page order. */
    @media (max-width: 1199.98px) {
        .vt-swap-row > .vt-col { display: contents !important; }
        .vt-swap-row > .vt-col > * { order: 3 !important; margin-left: calc(var(--bs-gutter-x) * .5); margin-right: calc(var(--bs-gutter-x) * .5); width: calc(100% - var(--bs-gutter-x)); }
        .vt-swap-row > .vt-col > .vt-m1 { order: 1 !important; }
        .vt-swap-row > .vt-col > .vt-m2 { order: 2 !important; }
    }
    /* Training page, 4 Dec: the Actions card, the shortcuts and the one tabbed box. */
    .vt-src { display: none !important; }
    .vt-actions-title { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); margin-bottom: .6rem; }
    /* Narrow header (4 Dec): first Create and Add comment, then the actions menu, show only their icon. */
    .vt-head { container-type: inline-size; }
    @container (max-width: 560px) { .vt-lbl-create { display: none; } }
    @container (max-width: 430px) { .vt-lbl-actions { display: none; } }
    .vt-headbtns { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: flex-end; }
    .vt-headbtns .btn { padding: .4rem .85rem; font-size: .9rem; font-weight: 600; line-height: 1.4; }
    .vt-headbtns .btn.vt-cta { padding: .4rem .95rem; box-shadow: none; }
    /* All header buttons one colour: VATSSA teal (4 Dec). */
    .vt-headbtns .btn, .vt-headbtns .btn.vt-cta { background: #0197b0; color: #fff; border-color: #0197b0; }
    .vt-headbtns .btn:hover, .vt-headbtns .btn:focus, .vt-headbtns .btn.show { background: #017d93; color: #fff; border-color: #017d93; }
    .vt-tabnav { display: flex; flex-wrap: wrap; gap: .25rem; padding: .6rem .75rem 0; background: #0197b0; border-radius: var(--bs-card-inner-border-radius, .35rem) var(--bs-card-inner-border-radius, .35rem) 0 0; }
    .vt-tabnav button { border: 0; background: transparent; color: rgba(255,255,255,.8); font-weight: 600; padding: .6rem 1rem; border-radius: .45rem .45rem 0 0; display: inline-flex; align-items: center; gap: .4rem; }
    .vt-tabnav button:hover { color: #fff; }
    .vt-tabnav button.active { background: var(--bs-body-bg); color: var(--bs-emphasis-color); }
    .vt-tabnav button i { font-style: normal; font-size: .72rem; font-weight: 700; background: #e0a800; color: #000; border-radius: 999px; padding: 0 .45rem; }
    /* Phones: the tabs as a three-column grid of equal buttons, every one in sight (22 Dec, member and training pages). */
    @media (max-width: 768px) {
        .vt-tabnav { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .35rem; padding: .6rem; }
        .vt-tabnav button { justify-content: center; padding: .45rem .3rem; border-radius: .45rem; font-size: .82rem; background: rgba(255,255,255,.12); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .vt-tabnav button.active { background: var(--bs-body-bg); }
    }
    .vt-tabbody > [data-vt-tab] > .card { box-shadow: none !important; border: 0; margin-bottom: 0 !important; border-radius: 0; }
    .vt-tabbody .card-header { background: transparent !important; border-bottom: 1px solid var(--bs-border-color); justify-content: flex-start !important; gap: .5rem; }
    .vt-tabbody .card-header .dropdown-menu { z-index: 1060; }
    .vt-tabbody .card-header h6 { display: none; }
    .vt-tabbody .card-header:not(:has(.btn, .dropdown, form, .vt-pill)) { display: none !important; }
    /* A more modern toolbar and filter look (4 Dec): rounded fields with a soft shadow, a search icon, pill links. */
    .vt-toolbar .form-control, .vt-toolbar .form-select, .vt-filterrow .form-control, .vt-filterrow .form-select {
        border-radius: 999px; border: 1px solid color-mix(in srgb, var(--bs-border-color) 80%, transparent);
        background-color: var(--bs-body-bg); box-shadow: 0 1px 3px rgba(0,0,0,.08); padding-left: .95rem; transition: border-color .15s, box-shadow .15s; }
    .vt-toolbar .form-control:focus, .vt-toolbar .form-select:focus, .vt-filterrow .form-control:focus, .vt-filterrow .form-select:focus {
        border-color: #0197b0; box-shadow: 0 0 0 3px color-mix(in srgb, #0197b0 22%, transparent); }
    .vt-toolbar input[type=search], .vt-filterrow input[type=search] { padding-left: 2.1rem;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='%238a9aa0'%3E%3Cpath d='M11.7 10.3a6 6 0 1 0-1.4 1.4l3.6 3.6 1.4-1.4-3.6-3.6zM6.5 11a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9z'/%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: .8rem center; background-size: .85rem; }
    .vt-toolbar .form-check-input { width: 2.3em; height: 1.25em; cursor: pointer; }
    .vt-toolbar .form-check-input:checked { background-color: #0197b0; border-color: #0197b0; }
    .vt-toolbar .links .btn { border-radius: 999px; padding: .35rem .9rem; font-weight: 600; border: 1px solid color-mix(in srgb, #0197b0 35%, transparent);
        background: color-mix(in srgb, #0197b0 9%, transparent); color: #0197b0; }
    .vt-toolbar .links .btn:hover { background: #0197b0; color: #fff; border-color: #0197b0; }
    .vt-toolbar .links .btn.btn-outline-success { border-color: color-mix(in srgb, #1f9d55 40%, transparent); background: color-mix(in srgb, #1f9d55 10%, transparent); color: #1f9d55; }
    .vt-toolbar .links .btn.btn-outline-success:hover { background: #1f9d55; color: #fff; }
    .vt-toolbar .links .badge { border-radius: 999px; }
    /* Filters under the column headers, as the standard CC tables (4 Dec). */
    .vt-filterrow th { padding-top: .45rem !important; padding-bottom: .55rem !important; vertical-align: middle; font-weight: 400; text-transform: none; letter-spacing: 0; }
    .vt-filterrow .form-control, .vt-filterrow .form-select { min-width: 7rem; }
    /* Open requests (4 Dec): every section has seven columns of the same width, so they line up down the page. */
    .vt-open-section table { table-layout: fixed; width: 100%; }
    .vt-open-section table th:nth-child(1) { width: 8%; } .vt-open-section table th:nth-child(2) { width: 24%; }
    .vt-open-section table th:nth-child(3) { width: 13%; } .vt-open-section table th:nth-child(4) { width: 13%; }
    .vt-open-section table th:nth-child(5) { width: 13%; } .vt-open-section table th:nth-child(6) { width: 13%; }
    .vt-open-section table th:nth-child(7) { width: 16%; }
    .vt-open-section table td { overflow-wrap: anywhere; }
    /* Pipeline picker, option A (4 Dec). */
    .vt-seg { display: inline-flex; flex-wrap: nowrap; max-width: 100%; overflow-x: auto; scrollbar-width: thin; gap: 2px; padding: 4px; border-radius: 999px; border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); }
    .vt-seg button { flex: 0 0 auto; white-space: nowrap; display: inline-flex; align-items: center; gap: .45rem; padding: .4rem 1rem; border: 0; border-radius: 999px; background: transparent; font-weight: 600; color: var(--bs-secondary-color); }
    .vt-seg button:hover { color: var(--bs-emphasis-color); }
    .vt-seg button i { font-style: normal; font-size: .75rem; font-weight: 700; padding: .05rem .5rem; border-radius: 999px; background: color-mix(in srgb, var(--bs-secondary-color) 22%, transparent); color: var(--bs-emphasis-color); }
    .vt-seg button.active { background: #0197b0; color: #fff; }
    .vt-seg button.active i { background: rgba(255,255,255,.25); color: #fff; }
    .vt-pipetabs .nav-link { display: flex; align-items: center; gap: .4rem; font-weight: 600; color: var(--bs-secondary-color); }
    .vt-pipetabs .nav-link.active { color: var(--bs-body-color); }
    .vt-pipetabs .count { font-weight: 400; font-size: .8rem; color: var(--bs-secondary-color); }
    .vt-pipetabs .dot { width: .45rem; height: .45rem; border-radius: 50%; background: #e0a800; }
    /* Open requests and tasks */
    .vt-hastask > td:first-child { box-shadow: inset 4px 0 #8e5cf0; }
    /* Action needed: an open request on a training */
    .vt-action { display: inline-flex; align-items: center; gap: .3rem; margin: .25rem .25rem 0 0; padding: .1rem .55rem; font-size: .75rem; line-height: 1.5; border-radius: 1rem;
        border: 1px solid color-mix(in srgb, #8e5cf0 45%, transparent); background: color-mix(in srgb, #8e5cf0 14%, transparent); color: #c4a8ff; }
    .vt-action span { opacity: .7; }
    .vt-action.late { border-color: color-mix(in srgb, #d64545 55%, transparent); background: color-mix(in srgb, #d64545 12%, transparent); color: #ff9b9b; }
    /* Special requests (3 Dec): green. Late still wins, so a week-old one shows red. */
    .vt-action.special:not(.late) { border-color: color-mix(in srgb, #1f9d55 55%, transparent); background: color-mix(in srgb, #1f9d55 15%, transparent); color: #6fdc9b; }
    .vt-hastask.special > td:first-child { box-shadow: inset 4px 0 #1f9d55; }
    .vt-special-badge { background: #1f9d55; color: #fff; }
    /* Collapsible sections (Open requests): closed by default, open on click or while a filter is on. */
    .vt-collapsible > .card-header { cursor: pointer; user-select: none; }
    .vt-collapsible > .card-header .vt-chev { transition: transform .15s; color: #fff; }
    .vt-collapsible:not(.open):not(.forced) > .card-body { display: none; }
    .vt-collapsible.open > .card-header .vt-chev, .vt-collapsible.forced > .card-header .vt-chev { transform: rotate(90deg); }
    .vt-todo { background: #8e5cf0; color: #fff; }
    .vt-table td > .vt-action { margin: 0; vertical-align: middle; }
    button.vt-action { cursor: pointer; }
    button.vt-action:hover { filter: brightness(1.2); }
    /* Action needed (4 Dec): each request its own block. Routine requests purple, special ones green. */
    .vt-needs { border: 0; background: transparent; padding: 0; }
    .vt-needs .lbl { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); margin-bottom: .4rem; }
    .vt-needs .row-item { display: flex; gap: .7rem; align-items: center; padding: .6rem .8rem; margin-bottom: .45rem; border-radius: .5rem;
        border: 1px solid color-mix(in srgb, #8e5cf0 40%, transparent); border-left: 4px solid #8e5cf0; background: color-mix(in srgb, #8e5cf0 9%, transparent); }
    .vt-needs .row-item > i { color: #b794ff; width: 1.1rem; text-align: center; font-size: 1rem; }
    .vt-needs .row-item .btn { border-color: #8e5cf0; color: #b794ff; }
    .vt-needs .row-item .btn:hover { background: #8e5cf0; color: #fff; }
    .vt-needs .row-item.special { border-color: color-mix(in srgb, #1f9d55 45%, transparent); border-left-color: #1f9d55; background: color-mix(in srgb, #1f9d55 11%, transparent); }
    .vt-needs .row-item.special > i { color: #3ccf7f; }
    .vt-needs .row-item.special .btn { border-color: #1f9d55; color: #3ccf7f; }
    .vt-needs .row-item.special .btn:hover { background: #1f9d55; color: #fff; }
    .vt-who { display: inline-flex; align-items: center; gap: .35rem; white-space: nowrap; font-size: .75rem; font-weight: 700; padding: .25rem .65rem; border-radius: 999px;
        color: #3ccf7f; background: color-mix(in srgb, #1f9d55 16%, transparent); border: 1px solid color-mix(in srgb, #1f9d55 45%, transparent); }
    .vt-taskpill { font-size: .72rem; padding: .05rem .4rem; border-radius: 1rem; background: color-mix(in srgb, #8e5cf0 18%, transparent); color: #b794ff; white-space: nowrap; }
    /* Staff bar on the training page */
    .vt-head .who { font-size: 1.35rem; font-weight: 700; line-height: 1.2; }
    .vt-head .who a { color: inherit; text-decoration: none; }
    /* Training page header, three levels (3 Dec). */
    .vt-sub { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem .6rem; margin-top: .45rem; }
    .vt-sub .area { font-size: .92rem; color: var(--bs-emphasis-color); opacity: .85; }
    /* Key facts spread over the full width (4 Dec): no empty columns on the right, no wrapped email. */
    .vt-key { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .75rem 2.5rem; margin: 1.1rem 0 0; }
    .vt-key > div { min-width: 7rem; }
    .vt-key .text-break { word-break: normal !important; overflow-wrap: anywhere; }
    .vt-key dt { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-key dd { margin: .1rem 0 0; font-size: 1.15rem; font-weight: 600; color: var(--bs-emphasis-color); }
    .vt-details { margin-top: 1rem; padding-top: .8rem; border-top: 1px solid var(--bs-border-color); }
    .vt-details-title { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); margin-bottom: .5rem; }
    .vt-details dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); gap: .55rem 2rem; margin: 0; }
    .vt-details dt { font-size: .75rem; font-weight: 600; color: var(--bs-secondary-color); }
    .vt-details dd { margin: 0; font-size: .85rem; color: var(--bs-secondary-color); }
    .vt-details dd .vt-pill { font-size: .72rem; padding: .1rem .5rem; }
    details.vt-details > summary { cursor: pointer; list-style: none; margin-bottom: 0; }
    details.vt-details > summary::before { content: '\25B8'; font-size: .6rem; margin-right: .4rem; display: inline-block; transition: transform .15s; }
    details.vt-details[open] > summary { margin-bottom: .5rem; }
    details.vt-details[open] > summary::before { transform: rotate(90deg); }
    /* Folded cards for the mentor's training page (3 Dec): Theory, Application, Requests. */
    details.vt-fold { margin-bottom: 1.5rem; }
    details.vt-fold > summary { cursor: pointer; list-style: none; padding: .8rem 1.25rem; color: var(--bs-emphasis-color); font-weight: 700; }
    details.vt-fold > summary:hover { color: #0197b0; }
    details.vt-fold > .card { box-shadow: none !important; margin-bottom: 0 !important; border-radius: 0; border-left: 0; border-right: 0; border-bottom: 0; }
    details.vt-fold > summary::before { content: '\25B8'; font-size: .65rem; margin-right: .5rem; display: inline-block; transition: transform .15s; }
    details.vt-fold[open] > summary { border-bottom: 1px solid var(--bs-border-color); }
    details.vt-fold[open] > summary::before { transform: rotate(90deg); }
    details.vt-fold > summary .vt-pill { margin-left: .5rem; font-weight: 600; }
    /* The two buttons that matter most on the training page: Actions and Create (4 Dec). */
    .btn.vt-cta { background: #fff; color: #0b3b45; border-color: #fff; font-weight: 700; padding: .45rem 1rem; box-shadow: 0 2px 8px rgba(0,0,0,.25); }
    .btn.vt-cta:hover, .btn.vt-cta:focus, .btn.vt-cta.show { background: #e6f7fa; color: #0b3b45; border-color: #e6f7fa; }
    .vt-head .btn.vt-cta { background: #0197b0; color: #fff; border-color: #0197b0; }
    .vt-head .btn.vt-cta:hover, .vt-head .btn.vt-cta:focus, .vt-head .btn.vt-cta.show { background: #017d93; color: #fff; border-color: #017d93; }
    .vt-head .vt-exc { background: transparent; border-color: var(--bs-border-color); color: var(--bs-secondary-color); font-size: .8rem; }
    .vt-head .meta { color: var(--bs-secondary-color); font-size: .9rem; margin-top: .15rem; }
    .vt-chips { display: flex; flex-wrap: wrap; gap: .35rem; margin-top: .6rem; }
    .vt-exc { margin-top: .75rem; padding: .5rem .75rem; border-radius: .5rem; background: color-mix(in srgb, #e0a800 9%, transparent); border: 1px solid color-mix(in srgb, #e0a800 35%, transparent); font-size: .85rem; }
    .vt-exc li { padding: .1rem 0; }
    .vt-sbar { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 0; }
    .vt-sbar .blk { padding: .25rem 1.25rem .5rem; border-left: 1px solid var(--bs-border-color); }
    .vt-sbar .blk:first-child { border-left: 0; padding-left: 0; }
    .vt-sbar .lbl { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-sbar .now { font-weight: 600; margin: .2rem 0 .6rem; min-height: 1.5rem; }
    .vt-sbar .now .sub { display: block; font-weight: 400; font-size: .8rem; color: var(--bs-secondary-color); }
    .vt-sbar .btns { display: flex; flex-wrap: wrap; gap: .4rem; }
    @media (max-width: 767px) { .vt-sbar .blk { border-left: 0; padding-left: 0; border-top: 1px solid var(--bs-border-color); padding-top: .75rem; } .vt-sbar .blk:first-child { border-top: 0; } }
    /* Staff bar (3 Dec): one next step and its button, the rest under More actions, then the facts. */
    .vt-next { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; justify-content: space-between; }
    .vt-next .txt { font-size: 1.02rem; font-weight: 600; flex: 1 1 18rem; }
    .vt-next .txt .lbl { display: block; font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); margin-bottom: .1rem; }
    .vt-next .acts { display: flex; flex-wrap: wrap; gap: .5rem; }
    .vt-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: .5rem 1.5rem; margin: 1rem 0 0; padding-top: .85rem; border-top: 1px solid var(--bs-border-color); }
    .vt-facts dt { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-facts dd { margin: .1rem 0 0; font-size: .9rem; }
    /* Open requests toolbar (3 Dec). */
    .vt-toolbar { display: flex; flex-wrap: wrap; gap: .6rem 1rem; align-items: center; justify-content: space-between; }
    .vt-toolbar .filters { display: flex; flex-wrap: wrap; gap: .5rem .75rem; align-items: center; }
    .vt-toolbar .filters .form-control { width: 13rem; } .vt-toolbar .filters .form-select { width: 10rem; }
    .vt-toolbar .links { display: flex; flex-wrap: wrap; gap: .4rem; }
    .vt-offline { display: flex; flex-wrap: wrap; gap: .4rem .6rem; align-items: center; padding: .55rem .85rem; border-radius: .5rem; font-size: .88rem;
        border: 1px solid color-mix(in srgb, #8e5cf0 45%, transparent); background: color-mix(in srgb, #8e5cf0 10%, transparent); }
</style>
@endonce
