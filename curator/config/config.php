<?php
// Content Curator defaults. Keys never go here: the module reads the same secrets.php as the avatar interviewer.
declare(strict_types=1);
return [
    'types'           => ['docx', 'pptx', 'xlsx', 'txt', 'md', 'csv', 'pdf'],  // pdf text is read in the browser
    'max_text'        => 400000,   // characters kept from one document
    'max_sections'    => 60,
    'section_target'  => 3500,     // characters per section before splitting
    'section_min'     => 280,      // smaller sections are merged into the next
    'max_pdf_pages'   => 300,
    'ai_max_tokens'   => 2200,
    'ai_timeout'      => 60,
    'draft_per_min'   => 30,       // drafting requests per user per minute
    'max_facts'       => 8, 'max_checks' => 4, 'max_misconceptions' => 4, 'max_tasks' => 4,
    'support_min'     => 0.6,      // share of an item's key words that must appear in the source
];
