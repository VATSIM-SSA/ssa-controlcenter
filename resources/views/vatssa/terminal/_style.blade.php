{{-- VATSSA: the Terminal pages' form layout: a label column and rows split by one rule. --}}
<style>
    .tl-form { max-width: 62rem; }
    .tl-row dd, .tl-row p { margin-bottom: 0; }
    .tl-row { display: grid; grid-template-columns: 11rem 1fr; gap: .25rem 1.5rem; padding: 1.1rem 0; }
    .tl-row + .tl-row { border-top: 1px solid var(--bs-border-color-translucent); }
    .tl-row > .tl-label { font-weight: 600; padding-top: .35rem; }
    .tl-sub { margin-top: .9rem; }
    .tl-sub > .form-label { font-size: .875rem; color: var(--bs-secondary-color); margin-bottom: .3rem; }
    .tl-action + .tl-action { margin-top: .55rem; }
    .tl-action-fields { margin: .4rem 0 .2rem 1.75rem; max-width: 36rem; }
    .tl-rare summary { color: var(--bs-secondary-color); font-size: .875rem; cursor: pointer; margin-top: .9rem; }
    .tl-rare .tl-action .form-check-label::after { content: " · not normally used"; color: var(--bs-secondary-color); font-size: .8rem; }
    .tl-comment-text { font-size: .85rem; color: var(--bs-secondary-color); }
    @media (max-width: 767.98px) { .tl-row { grid-template-columns: 1fr; } .tl-row > .tl-label { padding-top: 0; } }
</style>
