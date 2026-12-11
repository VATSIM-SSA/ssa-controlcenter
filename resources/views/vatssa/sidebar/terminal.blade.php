{{-- VATSSA: Terminal log and Query user in the sidebar. Included from layouts/sidebar.blade.php. --}}
@can('vatssa.terminal.view')
    <x-sidebar.section icon="fa-terminal" title="Terminal" :active="Route::is('vatssa.terminal.*')" id="collapseTerminal">
        <x-sidebar.item :href="route('vatssa.terminal.index')" title="Terminal log" collapse />
        @can('vatssa.terminal.log')
            <x-sidebar.item :href="route('vatssa.terminal.create')" title="Log a profile opened" collapse />
        @endcan
        <x-sidebar.item :href="route('vatssa.terminal.stats')" title="Statistics" collapse />
        @can('vatssa.terminal.comments.manage')
            <x-sidebar.item :href="route('vatssa.terminal.comments')" title="Preset comments" collapse />
        @endcan
    </x-sidebar.section>
@endcan
@can('vatssaQueryUser')
    <x-sidebar.item :href="route('vatssa.query-user')" icon="fa-magnifying-glass" title="Query user" :active="Route::is('vatssa.query-user')" />
@endcan
