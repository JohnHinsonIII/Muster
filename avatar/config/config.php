<?php
// Avatar interviewer defaults. Change behaviour here; keys and voice IDs never go in this file (see secrets.example.php).
declare(strict_types=1);
return [
    // Built-in avatars seeded the first time the module runs. Admins edit, reorder, add and deactivate them in
    // Administration > Avatar interviewer; adding a fifth (or fiftieth) needs no code change.
    'seed_personas' => [
        ['id' => 'jill',  'name' => 'Jill',  'gender' => 'f', 'title' => 'Senior learning advisor', 'active' => 1],
        ['id' => 'kevin', 'name' => 'Kevin', 'gender' => 'm', 'title' => 'Operations interviewer',  'active' => 1],
        ['id' => 'katie', 'name' => 'Katie', 'gender' => 'f', 'title' => 'Knowledge capture lead',   'active' => 1],
        ['id' => 'mike',  'name' => 'Mike',  'gender' => 'm', 'title' => 'Field practice coach',     'active' => 1],
        ['id' => 'mary',  'name' => 'Mary',  'gender' => 'f', 'title' => 'Program analyst',          'active' => 0],
    ],
    'max_followups'   => 1,       // follow-up questions per interview question
    'turn_max_chars'  => 4000,    // longest answer accepted per turn
    'ai_max_tokens'   => 700,
    'ai_timeout'      => 40,
    'doc_passages'    => 3,       // document passages added to the AI context per turn
    'doc_max_files'   => 40,
    'tts_max_chars'   => 900,     // longest single line sent to the natural voice service
    'tts_per_minute'  => 40,
    'upload_max_mb'   => 4,       // portrait upload limit
    'defaults' => [               // settings used until an admin saves their own
        'voice_mode' => 'off',    // natural voices: 'off' = nobody (free voices for everyone), 'all' = everyone
        'daily_chars' => 20000, 'month_chars' => 0,   // 0 = no cap
    ],
];
