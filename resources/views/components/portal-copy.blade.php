{{-- Объявление на портале: две кнопки — скопировать номер и скопировать ссылку. Нет ссылки — только номер, и наоборот. --}}
@props (['number' => null, 'url' => null])

<span class="inline-flex items-center">
    @if (filled($number))
        <x-copy-button
            :value="$number"
            :label="__('gshome.listings.copy_id')"
            :copied="__('gshome.listings.id_copied')"
            data-copy-portal-number="{{ $number }}"
        />
    @endif
    @if (filled($url))
        <x-copy-button
            :value="$url"
            icon="heroicon-m-link"
            :label="__('gshome.listings.copy_link')"
            :copied="__('gshome.listings.link_copied')"
            data-copy-portal-link="{{ $url }}"
        />
    @endif
</span>
