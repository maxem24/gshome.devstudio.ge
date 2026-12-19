<?php

// Ключи, которых нет в переводе Filament: без них в интерфейсе английский текст.
return [
    'form' => [
        'password' => [
            'validation_attribute' => 'პაროლი',
        ],
        'password_confirmation' => [
            'validation_attribute' => 'პაროლის დადასტურება',
        ],
        'current_password' => [
            'label' => 'მიმდინარე პაროლი',
            'below_content' => 'უსაფრთხოებისთვის დაადასტურეთ პაროლი.',
            'validation_attribute' => 'მიმდინარე პაროლი',
        ],
    ],
    'notifications' => [
        'throttled' => [
            'title' => 'ძალიან ბევრი მოთხოვნა. სცადეთ ხელახლა :seconds წამში.',
            'body' => 'სცადეთ ხელახლა :seconds წამში.',
        ],
    ],
];
