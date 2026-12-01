<x-admin::layouts>
    <x-slot:title>
        {{ $worker->name }} schedule
    </x-slot>

    @include('admin::contacts.workers.partials.timetable', ['mode' => 'admin'])
</x-admin::layouts>
