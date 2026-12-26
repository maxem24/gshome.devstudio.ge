{{-- Площадка и номер объявления в плитке, с копированием номера и ссылки. --}}
@php ($record = $getRecord())
<x-portal-line :record="$record" />
