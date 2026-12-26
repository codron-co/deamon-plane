<?php

return [
    'title' => 'Site assistant',
    'lede' => 'Prepares what the customer writes under Site Requests. It only drafts; the customer publishes. For each request it uses a key that lasts 15 minutes and opens only that request.',
    'toggle' => 'Site assistant for :name',
    'states' => [
        'off' => 'Off',
        'on' => 'On',
        'opening' => 'Sending to the site',
        'closing' => 'Switching off',
        'failed' => 'Did not reach the site',
        'stopped' => 'Stopped',
        'unsupported' => 'Not supported',
        'module_off' => 'Module off',
        'no_agent' => 'Not connected',
    ],
    'hints' => [
        'off' => 'The customer can write requests, the assistant does not look at them.',
        'on' => 'The assistant prepares requests, the customer publishes.',
        'opening' => 'Starts working once the site confirms.',
        'closing' => 'Takes no new request. Even without the site\'s answer the key in use dies within 15 minutes.',
        'failed' => 'The assistant is not working on this site; it will be tried again.',
        'stopped' => 'Stopped for all sites in Settings.',
        'unsupported' => 'The CMS version of this site does not support the assistant. It can be switched on after an update.',
        'module_off' => 'Switch on the Site Requests module on the site first.',
        'no_agent' => 'Plane is not connected to this site.',
    ],
    'confirm' => [
        'enable' => 'From now on the assistant prepares what is written under Site Requests. The customer still publishes.',
        'enable_label' => 'Switch on',
        'stop_title' => 'Stop on all sites',
        'stop' => 'The assistant takes no request from any site and the keys in use become invalid. Unfinished drafts are kept. The choice per site is kept.',
        'resume_title' => 'Run again',
        'resume' => 'The assistant starts working again on the sites where it is on.',
    ],
    'actions' => [
        'stop' => 'Stop all',
        'resume' => 'Run again',
    ],
    'fleet' => [
        'running' => 'Running',
        'stopped' => 'Stopped',
        'kept' => '{0} No site is chosen|{1} Goes on for :count site when run again|[2,*] Goes on for :count sites when run again',
        'sites' => '{0} Not on for any site|{1} On for :count site|[2,*] On for :count sites',
    ],
    'flash' => [
        'enabled' => 'Site assistant switched on: :name.',
        'disabled' => 'Site assistant switched off: :name.',
        'failed' => 'The choice is saved but the site was not reached. The assistant is not working yet; it will be tried again.',
        'stopped' => '{0} Assistant stopped. It was not on for any site.|{1} Assistant stopped. Telling :count site.|[2,*] Assistant stopped. Telling :count sites.',
        'resumed' => '{0} Assistant running again. It is not on for any site yet.|{1} Assistant running again. Telling :count site.|[2,*] Assistant running again. Telling :count sites.',
    ],
];
