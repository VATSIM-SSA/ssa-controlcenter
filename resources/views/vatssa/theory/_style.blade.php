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
    button.vt-action { cursor: pointer; }
    button.vt-action:hover { filter: brightness(1.2); }
    .vt-needs { border: 1px solid color-mix(in srgb, #8e5cf0 40%, transparent); background: color-mix(in srgb, #8e5cf0 8%, transparent); border-radius: .5rem; padding: .5rem .75rem; }
    .vt-needs .lbl { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #b794ff; margin-bottom: .25rem; }
    .vt-needs .row-item { display: flex; gap: .6rem; align-items: flex-start; padding: .4rem 0; border-top: 1px solid color-mix(in srgb, #8e5cf0 20%, transparent); }
    .vt-needs .row-item:first-of-type { border-top: 0; }
    .vt-needs .row-item > i { margin-top: .25rem; color: #b794ff; width: 1rem; text-align: center; }
    .vt-taskpill { font-size: .72rem; padding: .05rem .4rem; border-radius: 1rem; background: color-mix(in srgb, #8e5cf0 18%, transparent); color: #b794ff; white-space: nowrap; }
    /* Staff bar on the training page */
    .vt-head .who { font-size: 1.35rem; font-weight: 700; line-height: 1.2; }
    .vt-head .who a { color: inherit; text-decoration: none; }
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
</style>
@endonce
