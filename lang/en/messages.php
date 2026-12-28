<?php

declare(strict_types=1);

return [
    'title' => 'Newsletter',

    'permissions' => [
        'configure' => 'Configure the newsletter',
    ],

    'settings' => [
        'navigation' => 'Newsletter',
        'title' => 'Newsletter',
        'save' => 'Save',
        'test_connection' => 'Test connection',

        'connection' => 'Mailchimp connection',
        'connection_description' => 'The site keeps no subscribers: every sign-up goes to the Mailchimp list, which sends the confirmation email. Campaigns are still prepared in Mailchimp.',
        'consent' => 'Consent',
        'consent_description' => 'What people accept when they subscribe on the site.',

        'fields' => [
            'provider' => 'Provider',
            'api_key' => 'API key',
            'server' => 'Server',
            'list' => 'List',
            'consent_text' => 'Consent text',
            'privacy_url' => 'Link to the privacy policy',
        ],

        'helpers' => [
            'api_key' => 'Created in Mailchimp, under Profile → Extras → API keys.',
            'api_key_stored' => 'A key is saved and is never shown again. Leave this empty to keep it or type another one to change it.',
            'server' => 'Taken from the key: whatever follows the last dash.',
            'list' => 'Press "Test connection" to load the lists of the account.',
            'list_changed' => 'The copy and the erasure of a person\'s data only look at the list saved here. If you change it, whoever is still on the old one is left out: delete it or empty it in Mailchimp.',
            'consent_text' => 'Shown next to the box that must be ticked to subscribe.',
            'privacy_url' => 'A full address (https://…) or a path of this site (/privacy).',
        ],

        'consent_default' => 'I want to receive the newsletter by email. I can unsubscribe at any time from the link in every issue.',

        'errors' => [
            'api_key_required' => 'Type the API key.',
            'api_key_malformed' => 'This does not look like a Mailchimp key: it ends with a dash and the server (for example, -us21).',
            'privacy_url' => 'Type an address starting with https:// or a path of this site starting with /.',
        ],

        'last_check' => [
            'never' => 'The connection has not been checked yet',
            'never_description' => 'The newsletter does not appear on the site until the settings are saved with a working connection.',
            'ok' => 'Connection working (checked on :date)',
            'failed' => 'The last check failed (:date)',
            'ok_description' => 'The connection is checked again every day.',
            'failed_hidden' => 'The newsletter is hidden from the site while the connection does not work. It is checked again every 30 minutes and when the settings are saved.',
            'refused_streak' => 'Mailchimp has refused or failed :count sign-ups in a row',
            'refused_streak_description' => 'The connection works, so the newsletter is still shown. Review the required fields of the audience in Mailchimp.',
        ],

        'failures' => [
            'unreachable' => 'Mailchimp does not answer. Try again in a few minutes.',
            'invalid_api_key' => 'Mailchimp does not accept the API key.',
            'list_not_found' => 'No list is chosen, or it no longer exists in the account.',
            'request_failed' => 'Mailchimp refused the request.',
            'not_configured' => 'The API key or the list is missing.',
            'unreadable_record' => 'The application key changed and the site can no longer tell who has to be deleted. The newsletter settings explain what to do.',
            'impersonation' => 'Mailchimp is not called while you impersonate another account.',
        ],

        'notifications' => [
            'connected' => 'Connection working',
            'choose_list' => 'Choose the list and save.',
            'not_connected' => 'Could not connect',
            'saved' => 'Settings saved',
            'saved_available' => 'The connection works: the newsletter can now appear on the site.',
            'saved_unavailable' => 'Settings saved without a connection',
            'hidden_until_connected' => 'The newsletter does not appear on the site until the connection works.',
        ],
    ],

    'provider_down' => [
        'section' => 'Newsletter',
        'label' => 'Notice that Mailchimp stopped working',
        'description' => 'Notice, for whoever configures the newsletter, when Mailchimp stops accepting the key or the list and the newsletter is hidden from the site.',
        'notice' => 'The newsletter is hidden: the connection with Mailchimp failed',
        'mail' => [
            'subject' => 'The newsletter is hidden: the connection with Mailchimp failed',
            'greeting' => 'Hello, :name',
            'body' => 'The check of the connection with Mailchimp failed and the newsletter no longer appears on the site.',
            'hint' => 'Review the key and the list in the newsletter settings and save them: if the connection works, the newsletter appears again. It is also checked again every 30 minutes while it is hidden.',
            'action' => 'Open the newsletter settings',
        ],
        'refused_sign_ups' => [
            'notice' => 'Mailchimp is refusing newsletter sign-ups',
            'reason' => 'Mailchimp refuses sign-ups although the connection works: review the required fields of the audience.',
            'mail' => [
                'subject' => 'Mailchimp is refusing newsletter sign-ups',
                'body' => 'The connection with Mailchimp works, but several sign-ups in a row have been refused. The newsletter is still shown on the site.',
                'hint' => 'This usually happens when the Mailchimp list has required fields (in the audience) that the form does not ask for. Review those fields in Mailchimp and try a test sign-up.',
            ],
        ],
    ],

    'erasures' => [
        'label' => 'People still to be deleted from Mailchimp',
        'description' => 'A notice, for whoever configures the newsletter, when somebody who asked for their data to be erased cannot be deleted from Mailchimp.',
        'mandatory_reason' => 'Somebody\'s data should already be erased.',
        'notice' => '{1} :count person still has to be deleted from Mailchimp|[2,*] :count people still have to be deleted from Mailchimp',
        'mail' => [
            'body' => '{1} The data of :count person was erased from the site, but Mailchimp still keeps them on the newsletter list.|[2,*] The data of :count people was erased from the site, but Mailchimp still keeps them on the newsletter list.',
            'hint' => 'The site tries every hour. If it does not sort itself out, open the newsletter settings: they say what is missing.',
        ],
        // The keys are the values of the core's ModuleRemoval
        'removal' => [
            'disable' => '{1} :count person still has to be deleted from Mailchimp. While the module is disabled, the site will not delete them nor remind you that they are still waiting. It will try again once you enable it.|[2,*] :count people still have to be deleted from Mailchimp. While the module is disabled, the site will not delete them nor remind you that they are still waiting. It will try again once you enable it.',
            'uninstall_keeping_data' => '{1} :count person still has to be deleted from Mailchimp. They stay on record, but the site will not try again until you install and enable the module again. If you do not plan to, cancel, enable it and look in System, Settings, Newsletter for what is missing to delete them.|[2,*] :count people still have to be deleted from Mailchimp. They stay on record, but the site will not try again until you install and enable the module again. If you do not plan to, cancel, enable it and look in System, Settings, Newsletter for what is missing to delete them.',
            'uninstall_deleting_data' => '{1} :count person still has to be deleted from Mailchimp. If you delete the module\'s data, that record is lost and the site will not try again. To avoid it, cancel, enable the module and look in System, Settings, Newsletter for what is missing to delete them. If you no longer use Mailchimp, delete there every audience you have used with the site.|[2,*] :count people still have to be deleted from Mailchimp. If you delete the module\'s data, those records are lost and the site will not try again. To avoid it, cancel, enable the module and look in System, Settings, Newsletter for what is missing to delete them. If you no longer use Mailchimp, delete there every audience you have used with the site.',
        ],
        'panel' => [
            'heading' => '{1} :count person still has to be deleted from Mailchimp|[2,*] :count people still have to be deleted from Mailchimp',
            'since' => 'Their data is already erased from the site. The oldest one has been waiting since :date. The site tries every hour.',
            'reason' => 'Last attempt: :reason',
            'unreadable_heading' => '{1} There is :count person the site cannot delete right now|[2,*] There are :count people the site cannot delete right now',
            'unreadable_on' => 'on :from',
            'unreadable_between' => 'between :from and :until',
            'unreadable_body' => '{1} The application key changed and the site can no longer tell who they are. If whoever runs the server keeps the previous key, they can add it and the site will try again. Otherwise they have to be found and deleted by hand in Mailchimp. Their data was erased from the site :when. Audience ID: :lists. The help of this page explains how to look for them. Do not press "I have deleted them by hand" without having found them.|[2,*] The application key changed and the site can no longer tell who they are. If whoever runs the server keeps the previous key, they can add it and the site will try again. Otherwise they have to be found and deleted by hand in Mailchimp. Their data was erased from the site :when. Audience ID: :lists. The help of this page explains how to look for them. Do not press "I have deleted them by hand" without having found them all.',
            'unreadable_button' => '{1} I have deleted them by hand|[0,*] I have deleted them by hand',
            'unreadable_dialog_heading' => '{1} Have you deleted :count person by hand?|[0,*] Have you deleted :count people by hand?',
            'unreadable_dialog_description' => '{1} The site will no longer count them as waiting and will not be able to try again, even if the previous key turns up. If you have not found them, cancel and they will keep waiting. Anybody else still waiting stays as they are.|[0,*] The site will no longer count them as waiting and will not be able to try again, even if the previous key turns up. If you have not found them all, cancel and they will keep waiting. Anybody else still waiting stays as they are.',
            'retry' => 'Try again now',
            'retrying' => 'Trying again',
            'retrying_body' => 'Open the page again in a few minutes to see whether anybody is left.',
            'give_up' => 'Count as deleted',
            'give_up_heading' => '{1} Count :count person as deleted|[0,*] Count :count people as deleted',
            'give_up_description' => 'The site will stop trying to delete them and will not be able to try again. Use it only when they are no longer in Mailchimp, for instance because the account or the list is gone. If another one arrives meanwhile, it keeps waiting.',
            'give_up_confirmation' => 'I have checked that they are no longer in Mailchimp',
            'gave_up' => '{0} There was nobody to count as deleted|{1} :count person was counted as deleted|[2,*] :count people were counted as deleted',
        ],
    ],

    'block' => [
        'label' => 'Newsletter sign-up',
        'button_default' => 'Subscribe',
        'fields' => [
            'intro' => 'Introduction',
            'button_label' => 'Button text',
            'show_name' => 'Ask for the name',
        ],
        'helpers' => [
            'intro' => 'A sentence about the newsletter, above the form. Optional.',
            'show_name' => 'Adds an optional field for the name.',
        ],
    ],

    'subscribe' => [
        'page_title' => 'Newsletter',
        'page_description' => 'Subscribe to the association newsletter and get the news by email.',
        'check_your_email' => 'Check your email: we have sent you a link to confirm the subscription.',
        'fields' => [
            'email' => 'email address',
            'name' => 'name',
        ],
        'errors' => [
            'consent' => 'Tick the box to agree to receive the newsletter.',
            'too_many_attempts' => 'Too many attempts. Wait a few minutes and try again.',
        ],
    ],

    'registration' => [
        'label' => 'I want to receive the newsletter',
        'description' => 'Once you verify your email we will send you another one to confirm the subscription. You can unsubscribe whenever you like.',
    ],

    'profile' => [
        'errors' => [
            'verify_email' => 'Verify your account email to manage the subscription.',
            'too_many_attempts' => 'Too many attempts. Wait a few minutes and try again.',
        ],
    ],
];
