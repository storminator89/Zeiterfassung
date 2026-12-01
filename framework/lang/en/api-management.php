<?php
return [
 'title'=>'Manage API', 'contract'=>'Set up and toggle API access for this instance.',
 'enabled'=>'On', 'disabled'=>'Off', 'state'=>'Operating permission', 'revision'=>'Revision', 'key'=>'Signing key',
 'key_missing'=>'Not prepared yet', 'key_ready'=>'Metadata prepared; key checked when enabling and on use', 'key_operator'=>'Existing admitted operator profile; key checked when enabling',
 'key_blocked'=>'Private state unconfirmed. No automatic repair, replacement or retry.',
 'boundary'=>'Turning the API back on can restore access for valid tokens.',
 'password'=>'Your current password', 'confirm_enable'=>'Confirm API access.', 'confirm_disable'=>'Confirm disabling the API.',
 'confirm_key'=>'Create a new private API signing key.',
 'enable'=>'Check and enable API', 'enable_new'=>'Create API key and enable', 'disable'=>'Disable API',
 'key_secret'=>'Clients use personal API tokens.',
 'notice_enabled'=>'API permission confirmed: On.', 'notice_disabled'=>'API permission confirmed: Off.', 'notice_unchanged'=>'API state confirmed.',
];
