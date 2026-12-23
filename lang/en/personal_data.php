<?php

declare(strict_types=1);

return [
    'label' => 'Newsletter subscription',

    'categories' => [
        'subscription' => 'Email and name of whoever subscribes to the newsletter, and the status of their subscription',
        'subscription_purpose' => 'To send the newsletter with the news of the association. The list is in Mailchimp, which sends the mails',
        'provider' => 'What Mailchimp notes: IP, approximate location, language, opens, clicks, tags, groups and notes',
        'provider_purpose' => 'To prove the consent and to know whether the mails arrive and are read',
    ],

    'registration_choice' => [
        'label' => 'Newsletter asked for on registering',
        'category' => 'That the account ticked the newsletter box on registering, and when',
        'purpose' => 'To ask for the subscription once the person verifies their email. Deleted then, or after :days days',
        'asked_at' => 'Box ticked',
    ],

    'values' => [
        'none' => 'Not known',
        'yes' => 'Yes',
        'no' => 'No',
        'unnamed_group' => 'A group with no name',
    ],

    'records' => [
        'subscription' => 'Newsletter subscription',
        'fields' => 'Subscription details',
        'groups' => 'Tags and groups',
        'permissions' => 'Contact permissions',
        'note' => 'Note of the association',
    ],

    'fields' => [
        'list' => 'List',
        'status' => 'Status',
        'activity' => 'Activity',
        'tags' => 'Tags',
        'groups' => 'Groups',
        'date' => 'Date',
        'note' => 'Note',
        'numbered' => 'Field :name',
    ],

    'activity_cut' => 'There is more activity than fits in this copy: it holds the first :count entries Mailchimp gives',

    'facts' => [
        'email' => 'Email',
        'unsubscribe_reason' => 'Reason for leaving',
        'signup_ip' => 'IP the sign-up came from',
        'signup_at' => 'Sign-up asked for',
        'confirmation_ip' => 'IP it was confirmed from',
        'confirmed_at' => 'Sign-up confirmed',
        'changed_at' => 'Last change',
        'language' => 'Language',
        'email_type' => 'Format of the mails',
        'added_at' => 'Added to the list',
        'phone_changed_at' => 'Last change of the SMS',
        'one_to_one' => 'Accepts personal messages',
        'email_client' => 'Mail program',
        'source' => 'Where the sign-up came from',
        'phone' => 'Phone',
        'phone_status' => 'SMS subscription',
        'country' => 'Approximate country',
        'region' => 'Approximate region',
        'timezone' => 'Time zone',
        'latitude' => 'Approximate latitude',
        'longitude' => 'Approximate longitude',
        'open_rate' => 'Mails opened',
        'click_rate' => 'Mails with a click',
        'rating' => 'Mailchimp rating (1 to 5)',
        'vip' => 'Marked as VIP',
        'orders' => 'Orders',
        'orders_total' => 'Amount of the orders',
    ],

    'statuses' => [
        'subscribed' => 'Subscribed',
        'pending' => 'Waiting for confirmation',
        'unsubscribed' => 'Unsubscribed',
        'cleaned' => 'Mails do not reach this address',
        'archived' => 'Archived',
        'transactional' => 'Not subscribed',
        'other' => 'Another status: :value',
    ],

    'phone_statuses' => [
        'subscribed' => 'Subscribed',
        'pending' => 'Waiting for confirmation',
        'unsubscribed' => 'Unsubscribed',
        'nonsubscribed' => 'Not subscribed',
        'other' => 'Another status: :value',
    ],

    'email_types' => [
        'html' => 'Formatted',
        'text' => 'Text only',
        'other' => ':value',
    ],

    'bounces' => [
        'hard' => 'Permanent',
        'soft' => 'Temporary',
        'other' => ':value',
    ],

    'activities' => [
        'open' => 'Mail opened',
        'click' => 'Click in a mail',
        'sent' => 'Mail sent',
        'bounce' => 'Mail returned',
        'unsub' => 'Unsubscribed',
        'conversation' => 'Message',
        'marketing_permission' => 'Change of contact permissions',
        'signup' => 'Sign-up',
        'generic_signup' => 'Sign-up',
        'website_signup' => 'Sign-up from the website',
        'landing_page_signup' => 'Sign-up from a Mailchimp page',
        'squatter_signup' => 'Sign-up from a Mailchimp page',
        'ecommerce_signup' => 'Sign-up from a shop',
        'order' => 'Order',
        'event' => 'Event',
        'web_engagement' => 'Visit to the website',
        'survey_response' => 'Answer to a survey',
        'postcard_sent' => 'Postcard sent',
        'sms_bulk_sent' => 'SMS sent',
        'whatsapp_bulk_sent' => 'WhatsApp sent',
        'whatsapp_delivered' => 'WhatsApp delivered',
        'inbox_thread' => 'Conversation',
        'qbo_payment_link' => 'Payment link',
        'video_call_transcripts' => 'Transcript of a video call',
        'other' => 'Another activity: :value',
    ],

    'activity_details' => [
        'campaign' => 'Mail',
        'link' => 'Link',
        'bounce' => 'Kind of return',
        'reason' => 'Reason',
        'permission' => 'Permission',
        'origin' => 'Origin',
        'store' => 'Shop',
        'order' => 'Order number',
        'total' => 'Amount',
        'event' => 'Event',
        'survey' => 'Survey',
        'message' => 'Message',
    ],
];
