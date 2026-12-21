<?php

// Data retention: questions to the agent, the review page, the owner's report.
return [
    'question' => [
        'removed' => 'Property :title: the listing was taken down on :site and has not been updated. Check with the owner whether it is still available.',
        'active' => 'Property :title: no activity for a month. The listing on :site is still active. Ask the owner whether the property is still available.',
        'publication' => 'Your own listing is still published on a portal. If the property is no longer available, take it down.',
        'client' => 'Client No. :id: no activity for a while. Ask whether they are still looking.',
        'client_tag' => 'Client No. :id: not marked as tenant or buyer. Set the tag in the client card.',
        'answer_by' => 'Please answer by :date.',
        'remind' => 'Reminder.',
    ],
    'answers' => [
        'still_object' => 'Still available',
        'still_client' => 'Still looking',
        'snooze' => 'Remind me tomorrow',
        'gone_object' => 'Rented or sold',
        'gone_client' => 'Already found',
    ],
    'saved' => [
        'still' => 'Saved. The term starts over.',
        'snooze' => 'We will remind you tomorrow.',
        'gone' => 'Saved: no longer relevant.',
    ],
    'closed' => 'This question is already closed.',
    'forbidden' => 'You cannot answer this question.',
    'open_object' => 'Open property',
    'open_client' => 'Open client',
    'title' => 'Review',
    'on_review' => 'Under review',
    'set_tag' => 'Set tag',
    'empty' => 'No questions.',
    'tabs' => ['questions' => 'Questions'],
    'status' => [
        'waiting' => 'Waiting for an answer',
        'gone' => 'Marked as no longer relevant',
        'expired' => 'No answer',
    ],
    'protections' => [
        'deal' => 'deal',
        'agreement' => 'agreement',
        'exclusive' => 'exclusive',
        'viewing' => 'viewing',
        'publication' => 'published on a portal',
        'role' => 'also an owner',
    ],
    'report' => [
        'title' => 'Report',
        'mode' => [
            'off' => 'Retention is off: nobody is asked and nothing is deleted. The report uses real dates.',
            'report' => 'Report mode: nobody is asked and nothing is deleted. Real dates are used; whether a listing was taken down is judged by the Real Estate database.',
            'ask' => 'Questions are on, deletion is off. For old records the term counts from the day questions were switched on.',
        ],
        'groups' => [
            'delete' => 'Would be deleted',
            'stay' => 'Would stay: listing is active',
            'protected' => 'Protected',
            'no_tag' => 'No tag',
            'unknown' => 'No answer from the site',
        ],
        'hints' => [
            'delete' => 'If neither the agent nor the team lead answers.',
            'stay' => 'Listings active on the site are never deleted silently.',
            'protected' => 'A deal, an agreement, an exclusive, a viewing, a live publication or a second role of the client.',
            'no_tag' => 'The agent is asked to mark the client as tenant or buyer. Not deleted.',
            'unknown' => 'Will be checked later; nothing changes until then.',
        ],
        'pin' => 'Property No. :id',
        'client' => 'Client No. :id',
        'due' => 'expired :date',
        'closed' => 'Closed records are not included; their term will be decided together with deletion: agent assignments — :pins, properties — :objects, archived clients — :clients.',
    ],
];
