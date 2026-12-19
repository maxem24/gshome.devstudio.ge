<?php

// Ключи, которых нет в переводе Filament: без них в интерфейсе английский текст.
return [
    'column_manager' => [
        'actions' => [
            'apply' => [
                'label' => 'სვეტების გამოყენება',
            ],
            'reorder' => [
                'label' => 'სვეტის გადაადგილება',
            ],
            'reset' => [
                'label' => 'გასუფთავება',
            ],
        ],
    ],
    'columns' => [
        'actions' => [
            'label' => 'მოქმედება|მოქმედებები',
        ],
        'icon' => [
            'boolean' => [
                'true' => 'დიახ',
                'false' => 'არა',
            ],
        ],
    ],
    'actions' => [
        'reorder_record' => [
            'label' => 'ჩანაწერის გადაადგილება: :key',
        ],
        'toggle_record_content' => [
            'label' => 'ჩანაწერის გაშლა ან ჩაკეცვა: :key',
        ],
    ],
    'filters' => [
        'select' => [
            'relationship' => [
                'empty_option_label' => 'არცერთი',
            ],
        ],
    ],
    'loading' => 'იტვირთება...',
    'result_count' => '{0} შედეგი არ არის|[1,*] შედეგები: :count',
    'default_model_label' => 'ჩანაწერი',
];
