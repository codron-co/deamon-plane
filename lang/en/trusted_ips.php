<?php

return [
    'title' => 'Trusted agent IPs',
    'lede' => 'Requests from these addresses skip Turnstile verification only, on every Deamon site (office, Plane and Coolify servers). The list is pushed to the sites over the signed agent; no env, no redeploy. Labels stay in Plane.',
    'save' => 'Save and push to sites',
    'push' => 'Push to sites again',
    'push_site' => 'Push to this site again',
    'form_errors' => 'Fix the list and try again.',
    'list' => [
        'label' => 'Addresses',
        'hint' => 'One address per line: IP or CIDR, then an optional label (e.g. 212.154.90.79 Office). Public addresses only (no private, CGNAT, documentation or Cloudflare ranges); IPv4 at most /24 wide, IPv6 at most /48; up to :max addresses. An empty list clears it on every site.',
    ],
    'facts' => [
        'count' => 'Addresses',
        'updated' => 'Last change',
        'updated_by' => 'Changed by',
        'last_pushed' => 'Last fleet push',
    ],
    'not_set' => 'No list saved yet; nothing is pushed to the sites.',
    'rollout' => [
        'title' => 'Status on sites',
        'hint' => 'Live sites are counted. Saving pushes the list to every site in turn; sites that miss it are retried hourly and after each deploy.',
        'counts' => ':in_sync up to date · :pending pending · :failed failed · :cms_too_old older CMS · :no_agent_secret no agent secret',
        'failed' => 'Sites that refused the last push',
        'cms_too_old' => 'Older CMS (picks it up after a deploy)',
    ],
    'states' => [
        'in_sync' => 'Up to date',
        'pending' => 'Pending',
        'failed' => 'Failed',
        'cms_too_old' => 'Older CMS',
        'no_agent_secret' => 'No agent secret',
        'not_set' => 'No list',
    ],
    'site_line' => 'Trusted agent IPs',
    'errors' => [
        'invalid_entry' => 'Line :line: address could not be read.',
        'invalid_ip' => 'Line :line: ":ip" is not a valid IP or CIDR.',
        'invalid_prefix' => 'Line :line: ":ip" has an invalid prefix length.',
        'too_broad' => 'Line :line: ":ip" is too broad (IPv4 at most /:v4, IPv6 at most /:v6, IPv4-mapped IPv6 at most /:mapped).',
        'not_public' => 'Line :line: ":ip" is not a public internet address (private, loopback, link-local, CGNAT, documentation and reserved ranges are refused).',
        'cloudflare' => 'Line :line: ":ip" is a Cloudflare edge address; list the real client address instead.',
        'label_too_long' => 'Line :line: a label has at most :max characters.',
        'too_many' => 'At most :max addresses.',
        'not_set' => 'Save the list first.',
    ],
    'flash' => [
        'saved' => 'List saved; push queued to :count sites.',
        'push_queued' => 'Pushing the list to every site again.',
        'site_pushed' => ':site accepted the list.',
        'site_failed' => ':site did not accept the list: :error',
    ],
];
