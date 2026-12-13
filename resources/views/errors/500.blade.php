{{--
    The kitchen tablet's /dashboard gets a page that recovers by itself (MM-27);
    every other page gets Laravel's own, unchanged.
--}}
@if (request()->is('dashboard'))
    @include('errors.kiosk-outage')
@else
    @include('errors.laravel', ['code' => '500', 'message' => 'Server Error'])
@endif
