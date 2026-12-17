<?php

/** Public legal assets are approved site content; original PDFs are kept outside the project. */
$manifest = json_decode(file_get_contents(__DIR__.'/legal_documents_manifest.json'), true, 512, JSON_THROW_ON_ERROR);

return [
    'current' => [
        'integrazione' => 'e76a60a749f5780e7fdb1848ff8a83e1a92959d40bde082e31deb23a01f95139',
        'amd-rent' => 'fc60e7d1b28ff429df185c3e86008fae921f483f3c99e297d91af1bcf9a4e1e1',
        'era' => '76e688efade530f20ff87c8510920687759f143bc3baae0eba381cc7dc37de8f',
        'allegato-a' => '27decfe6a140f9b4afd939675d57f1dd8c98e7902ca28b06bcbb447d82b559c0',
    ],
    'documents' => $manifest['documents'],
    'booking_versions' => $manifest['booking_versions'],
];
