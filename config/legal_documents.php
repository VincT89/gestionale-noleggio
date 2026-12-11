<?php

/** Public legal assets are approved site content; original PDFs are kept outside the project. */
$manifest = json_decode(file_get_contents(__DIR__.'/legal_documents_manifest.json'), true, 512, JSON_THROW_ON_ERROR);

return [
    'current' => [
        'integrazione' => 'e76a60a749f5780e7fdb1848ff8a83e1a92959d40bde082e31deb23a01f95139',
        'amd-rent' => '3188251a3b61dd601363e34db3b6b98aac26f32de68ea1aebcfb1eac72843b09',
        'era' => '926fdd15393ff648633534444aa386d48738d3ecccd2a0b0f6fda079a9edeb19',
        'allegato-a' => '27decfe6a140f9b4afd939675d57f1dd8c98e7902ca28b06bcbb447d82b559c0',
    ],
    'documents' => $manifest['documents'],
    'booking_versions' => $manifest['booking_versions'],
];
