<?php
// ─────────────────────────────────────────────────────────────────────────────
// Muster avatar interviewer: secrets.
// Copy this file to ONE of these places (first match wins) and fill it in:
//   1. the path in the MUSTER_SECRETS environment variable
//   2. <Muster data folder>/secrets.php        (default: ../muster-data/secrets.php, outside the web root)
//   3. ../muster-secrets.php                    (the folder above public_html)
// Never put it inside public_html and never commit it. Keys are only used on the server;
// the browser never receives a key or a voice ID.
// ─────────────────────────────────────────────────────────────────────────────
return [
    // Claude writes the interviewer's lines and the field drafts. Leave empty to use the built-in scripted interviewer.
    'anthropic_key'   => '',
    'anthropic_model' => 'claude-sonnet-5-5',
    // 'anthropic_base' => 'https://api.anthropic.com',

    // ElevenLabs natural voices (optional). Who may use them and the character caps are set in Administration > Voices.
    'elevenlabs_key'   => '',
    'elevenlabs_model' => 'eleven_flash_v2_5',
    // 'elevenlabs_base' => 'https://api.elevenlabs.io',
    // Voice IDs by the "voice key" set on each avatar, plus a default for women and for men.
    'elevenlabs_voices' => [
        'women' => '',   // default for avatars marked as women
        'men'   => '',   // default for avatars marked as men
        // 'jill' => 'xxxxxxxxxxxxxxxxxxxx',
        // 'kevin' => 'xxxxxxxxxxxxxxxxxxxx',
    ],
];
