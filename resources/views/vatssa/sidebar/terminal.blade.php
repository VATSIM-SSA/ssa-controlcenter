{{-- VATSSA: Terminal log and Query user in the sidebar. Included from layouts/sidebar.blade.php.
     Logging an opening is a button on the log, as endorsements are created from their lists.
     Membership statistics sit under Reports, preset comments under Administration. --}}
@can('vatssa.terminal.view')
    <x-sidebar.item :href="route('vatssa.terminal.index')" icon="fa-terminal" title="Terminal log" :active="Route::is('vatssa.terminal.index') || Route::is('vatssa.terminal.create') || Route::is('vatssa.terminal.show')" />
@endcan
@can('vatssaQueryUser')
    <x-sidebar.item :href="route('vatssa.query-user')" icon="fa-magnifying-glass" title="Query user" :active="Route::is('vatssa.query-user')" />
@endcan
