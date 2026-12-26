@props (['record'])

<span
    class="flex shrink-0 items-center gap-1 text-xs whitespace-nowrap text-gray-500 dark:text-gray-400"
>
    {{ $record['source'] }} {{ $record['external_id'] ?? '' }}
    <x-portal-copy :number="$record['external_id'] ?? null" :url="$record['source_url'] ?? null" />
</span>
