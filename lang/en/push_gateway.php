<?php

return [
    'title' => 'Mobile push',
    'lede' => 'Notifications of the sites\' mobile apps go to Apple and Google from here. The keys stay in Plane; sites never see them.',
    'state_label' => 'State',
    'state' => [
        'running' => 'Running',
        'paused' => 'Stopped',
    ],
    'state_hint' => [
        'running' => 'Sites with notifications turned on can send.',
        'paused' => 'No site can send notifications since :time.',
    ],
    'pause' => [
        'title' => 'Stop all notifications?',
        'confirm' => 'No site can send mobile notifications until you start them again.',
        'stop' => 'Stop all notifications',
        'resume' => 'Start again',
    ],
    'no_http2' => 'PHP on the server has no HTTP/2 support; Apple accepts no other connection.',
    'kinds' => [
        'apns' => 'Apple',
        'fcm' => 'Google',
    ],
    'platforms' => [
        'ios' => 'iPhone',
        'android' => 'Android',
    ],
    'environments' => [
        'all' => 'Live and test',
        'production' => 'Live (App Store, TestFlight)',
        'sandbox' => 'Test (Xcode)',
    ],
    'statuses' => [
        'sent' => 'Sent',
        'gone' => 'Phone no longer receives',
        'retry' => 'To be tried later',
        'failed' => 'Not sent',
        'misconfigured' => 'Key or identity problem',
    ],
    'keys' => [
        'title' => 'Keys',
        'empty' => 'No keys saved.',
        'defined' => 'Defined, …:last4',
        'uses' => '{0} not used by any app|{1} used by :count app|[2,*] used by :count apps',
        'replace' => 'Replace key',
        'replace_hint' => 'The new key takes the place of the old one; apps that use it go on with the new key.',
        'delete' => 'Delete key',
        'delete_confirm' => 'Delete “:label”? This cannot be undone.',
    ],
    'add' => [
        'apns' => 'Add Apple key',
        'apns_hint' => 'The .p8 file downloaded from Apple Developer > Keys',
        'fcm' => 'Add Google key',
        'fcm_hint' => 'The JSON file downloaded from Firebase > Project settings > Service accounts',
        'secret_hint' => 'Stored encrypted and never shown again.',
        'save' => 'Save key',
    ],
    'fields' => [
        'label' => 'Name',
        'key_id' => 'Key ID',
        'team_id' => 'Team ID',
        'environment' => 'Environment',
        'key_file' => '.p8 file',
        'account_file' => 'Service account file (JSON)',
    ],
    'errors' => [
        'key_file' => 'The file is not a valid Apple push key (.p8, P-256).',
        'account_file' => 'The file is not a valid Google service account key.',
        'other_team' => 'Apps that use this key belong to another Apple team. Add a new key and pick it in the app.',
    ],
    'flash' => [
        'key_added' => 'Key saved.',
        'key_replaced' => 'Key replaced.',
        'key_deleted' => 'Key deleted.',
        'key_in_use' => 'An app uses this key; remove it from the app first.',
        'paused' => 'All notifications are stopped.',
        'resumed' => 'Notifications are running again.',
    ],
    'summary' => [
        'title' => 'Last 7 days',
        'empty' => 'Nothing sent.',
        'counts' => ':sent sent, :not_sent not sent',
    ],
];
