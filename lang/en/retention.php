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
];
