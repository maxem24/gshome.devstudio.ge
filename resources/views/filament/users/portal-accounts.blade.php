@if ($rows === [])
    <p class="text-sm text-gray-500">{{ __('gshome.portals.staff.empty') }}</p>
@else
    <dl class="grid gap-4 md:grid-cols-2">
        @foreach ($rows as $row)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <dt class="font-medium">{{ $row['name'] }}</dt>
                <dd class="mt-1 text-sm">
                    {{ __('gshome.portals.staff.login') }}: {{ $row['login'] }}
                </dd>
                <dd class="text-sm">{{ $row['status'] }}</dd>
                @if ($row['checkedAt'])
                    <dd class="text-sm text-gray-500">
                        {{ __('gshome.portals.staff.checked_at') }}: {{ $row['checkedAt'] }}
                    </dd>
                @endif
            </div>
        @endforeach
    </dl>
@endif
