<?php

return [
    'chat' => [
        'test' => 'GS Home test message: Telegram is connected.',
    ],
    'link' => [
        'hint' => 'To link Telegram, get a link in the system (account menu) and open it.',
        'user_linked' => 'Telegram linked. GS Home notifications will arrive here. To turn off: /stop',
        'company_linked' => 'Chat linked to company “:company”. Notifications about its deals and viewings will arrive here.',
        'expired' => 'The link has expired or was already used. Get a new one in the system.',
        'wrong_chat_type' => 'This link is meant for a different type of chat. Get the right one in the system.',
        'not_allowed' => 'Only an employee with a linked Telegram who may manage the company chat can link a group chat.',
        'stopped' => 'Telegram unlinked. You can link it again in the system.',
        'stop_none' => 'This chat is not linked to any account.',
        'unknown_button' => 'This button is no longer active.',
    ],
    'personal' => [
        'scheduled' => 'Viewing scheduled: :listing, :date at :time.',
        'rescheduled' => 'Viewing moved: :listing, was :from, now :date at :time.',
        'reminder_24h' => 'Reminder: viewing in 24 hours, :listing, :date at :time.',
        'reminder_2h' => 'Viewing soon: :listing, today at :time.',
        'outcome_request' => 'Viewing :listing, :date at :time, is over. How did it go?',
        'open_deal' => 'Open the deal',
        'lease_expiring' => 'In :days days (:date) the lease ends: :listing. Contact the tenant and the owner: renewal or a new option.',
        'open_tasks' => 'Open tasks',
    ],
    'outcome' => [
        'saved' => 'Outcome saved: :outcome',
        'already' => 'Outcome already recorded: :outcome',
        'edited' => 'Viewing :listing. Outcome: :outcome',
        'assign' => 'Schedule',
        'forbidden' => 'You are not allowed to record the outcome of this viewing.',
        'deal_closed' => 'The deal is closed, no outcome needed.',
        'not_linked' => 'This account is not linked to Telegram or is unavailable.',
    ],
    'company' => [
        'team' => ':lead\'s team',
        'viewing' => 'viewing',
        'viewing_moved' => 'viewing rescheduled, was :from',
        'opened' => ':agent opened a deal for :listing',
        'stage_changed' => ':agent: deal for :listing, stage «:stage»',
        'won' => 'Deal for :listing closed: :sum',
        'lost' => ':agent: deal for :listing closed without result',
        'lease_expiring' => 'In :days days (:date) the lease ends: :listing',
        'outcome' => ':agent: viewing :listing, :outcome',
    ],
    'unknown' => 'This button is no longer active.',
];
