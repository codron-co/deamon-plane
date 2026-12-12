<?php

return [
    'title' => 'Bot shield',
    'scope' => 'site traffic',
    'lede' => 'Counts or stops bots crawling the site, at the web server. Separate from the Turnstile check on forms. A mode picked here overrides the site owner\'s setting.',
    'loading' => 'Reading from the site…',
    'load_failed' => 'The bot shield could not be read.',
    'retry' => 'Try again',
    'refresh' => 'Read again',
    'working' => 'Applying…',
    'modes' => [
        'off' => 'Off',
        'observe' => 'Observe only',
        'enforce' => 'On',
        'auto' => 'Site setting',
    ],
    'facts' => [
        'stopped' => 'Stopped in the last 24 hours',
        'would_stop' => 'Would have been stopped in the last 24 hours',
        'mode' => 'Plane mode',
    ],
    'apply_error' => 'The site could not apply the setting to its web server: :error',
    'confirm' => [
        'title' => 'Bot shield mode',
        'label' => 'Apply',
        'off' => 'Turn protection off on :name? Bots are neither stopped nor counted.',
        'observe' => 'Only observe on :name? Bots are counted, not stopped.',
        'enforce' => 'Turn protection on for :name? Requests taken for bots no longer reach the site.',
        'auto' => 'Return :name to its own setting? Plane\'s choice is removed.',
    ],
    'flash' => [
        'saved' => 'Bot shield: :mode. The site applies it within a minute.',
        'fleet_queued' => 'Bot shield is being set to “:mode” on :count sites; the jobs are queued.',
    ],
    'errors' => [
        'cms_too_old' => 'This site\'s version has no bot shield.',
        'no_agent_secret' => 'The site has no Plane agent secret.',
        'no_base_url' => 'The site has no address.',
        'timeout' => 'The site did not answer in time.',
        'http_error' => 'The site could not be reached.',
        'invalid_response' => 'The site gave an unexpected answer.',
        'not_applied' => 'The site took the request but did not store the chosen mode.',
        'push_in_progress' => 'Another mode change is running on this site; try again shortly.',
        'request_failed' => 'The mode could not be changed.',
        'confirm_fleet' => 'This changes every live site: `confirmed: true` is required.',
        'other' => 'The site answered: :error',
    ],
];
