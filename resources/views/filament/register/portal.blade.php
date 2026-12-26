{{-- «Драйв»: номера объявлений на портале, у каждого — копирование номера и ссылки. --}}
<div class="fi-ta-text px-3 py-4 text-sm">
    @forelse ($getState() ?? [] as $posting)
        <div class="flex items-center gap-1 whitespace-nowrap">
            @if ($posting['url'])
                <a
                    href="{{ $posting['url'] }}"
                    target="_blank"
                    rel="noopener"
                    class="hover:underline"
                    >{{ $posting['number'] }}</a
                >
            @else
                <span>{{ $posting['number'] }}</span>
            @endif
            <x-portal-copy :number="$posting['number']" :url="$posting['url']" />
        </div>
    @empty
        <span class="text-gray-400 dark:text-gray-500">—</span>
    @endforelse
</div>
