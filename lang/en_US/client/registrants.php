<?php

return [
    'domain_label' => 'Domain',
    'status_label' => 'Status',
    'registrant_number_label' => 'Registrant Number',
    'registration_date_label' => 'Registration Date',
    'expires_label' => 'Expires At',
    'whois_privacy_label' => 'WHOIS Privacy',
    'nameservers_label' => 'Nameservers',
    'dns_label' => 'DNS Management',
    'forwarding_label' => 'Forwarding',
    'child_nameservers_label' => 'Child Nameservers',
    'whois_label' => 'WHOIS',
    'epp_code_label' => 'EPP Code',

    'action' => [
        'overview' => 'Overview',
        'nameservers' => 'Nameservers',
        'dns' => 'DNS Management',
        'forwarding' => 'Forwarding',
        'child_nameservers' => 'Child Nameservers',
        'whois' => 'WHOIS',
        'epp_code' => 'EPP Code',
        'whois_privacy' => 'WHOIS Privacy',
        'failed' => 'Unable to process this domain action. Please try again later or contact support.',
        'invalid_type' => 'Invalid action type configured for rendering.',
        'unavailable' => 'This action is not available for this domain.',
    ],

    'nameservers' => [
        'use_default' => 'Use Default Nameservers',
        'reset_default' => 'Nameservers reset to defaults successfully.',
        'updated' => 'Nameservers updated successfully.',
        'failed' => 'Unable to update nameservers. Please try again later or contact support.',
    ],

    'dns' => [
        'name_label' => 'Host / Name',
        'name_helper' => 'Use @ for the root domain, or a subdomain such as www or mail.',
        'type_label' => 'Type',
        'type_helper' => 'Select the DNS record type.',
        'content_label' => 'Value / Content',
        'content_helper' => 'Target IP address, hostname, or text value (for MX include priority, e.g. 10 mail.example.com).',
        'ttl_label' => 'TTL',
        'ttl_helper' => 'Time to live in seconds (default 3600).',
        'added' => 'DNS record added successfully.',
        'updated' => 'DNS record updated successfully.',
        'deleted' => 'DNS record deleted successfully.',
        'failed' => 'Unable to update DNS records. Please try again later or contact support.',
    ],

    'forwarding' => [
        'from_label' => 'Source Host',
        'from_helper' => 'Use @ for the root domain, or a subdomain prefix such as blog.',
        'to_label' => 'Destination URL',
        'to_helper' => 'Full target URL starting with http:// or https://.',
        'saved' => 'Forwarding rule saved successfully.',
        'deleted' => 'Forwarding rule deleted successfully.',
        'failed' => 'Unable to update forwarding rules. Please try again later or contact support.',
    ],

    'child_nameservers' => [
        'hostname_label' => 'Hostname Prefix',
        'hostname_helper' => 'Enter only the host prefix (e.g. ns1 for ns1.example.com).',
        'ip_address_label' => 'IP Address',
        'ip_address_helper' => 'IPv4 or IPv6 address for this nameserver host.',
        'added' => 'Child nameserver created successfully.',
        'updated' => 'Child nameserver updated successfully.',
        'deleted' => 'Child nameserver deleted successfully.',
        'failed' => 'Unable to update child nameservers. Please try again later or contact support.',
    ],

    'whois' => [
        'description' => 'Current registration status, dates, nameservers, and contact summary for this domain.',
        'status_label' => 'Domain Status',
        'dnssec_label' => 'DNSSEC',
        'created_at_label' => 'Created At',
        'updated_at_label' => 'Updated At',
        'expires_at_label' => 'Expires At',
        'nameservers_label' => 'Nameservers',
        'contacts_label' => 'Contacts',
        'contact_name_label' => 'Name',
        'contact_organization_label' => 'Organization',
        'contact_email_label' => 'Email',
        'contact_phone_label' => 'Phone',
        'contact_address_label' => 'Address',
        'failed' => 'Unable to retrieve WHOIS information. Please try again later or contact support.',
    ],

    'epp' => [
        'retrieved' => 'EPP code retrieved successfully.',
        'failed' => 'Unable to retrieve EPP code. Please try again later or contact support.',
    ],

    'privacy' => [
        'enabled' => 'WHOIS privacy enabled.',
        'disabled' => 'WHOIS privacy disabled.',
        'failed' => 'Unable to update WHOIS privacy. Please try again later or contact support.',
    ],
];
