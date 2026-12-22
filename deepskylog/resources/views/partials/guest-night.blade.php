{{-- What a guest sees instead of the date field of /moon, /jupiter-saturn and /mars-venus: they only see tonight (App\Support\GuestNight). --}}
<span class="block py-2 text-sm text-gray-200">{{
    \Carbon\Carbon::parse($night)
        ->locale(app()->getLocale())
        ->isoFormat("ddd LL")
}}</span>
<a
    href="{{ route("login") }}"
    class="block text-xs text-blue-400 hover:underline"
    >{{
        __(
            "Log in to choose another night",
        )
    }}</a
>
