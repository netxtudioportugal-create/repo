<?php

return [

    /*
    | The locale set, frozen at Gate 0: en-US, pt-BR, es-419, uk-UA, ru-UA.
    | These codes are used everywhere (content, learners, lang/ folders).
    | "menu" is the short label in the language menu and is display only.
    | ru-UA is Russian for Ukrainian and diaspora families (never ru-RU) and is
    | listed right after Ukrainian, per the Framing Language document.
    */
    'locales' => [
        'en-US' => ['name' => 'English', 'menu' => 'EN', 'html' => 'en-US'],
        'pt-BR' => ['name' => 'Português (Brasil)', 'menu' => 'PT', 'html' => 'pt-BR'],
        'es-419' => ['name' => 'Español', 'menu' => 'ES', 'html' => 'es-419'],
        'uk-UA' => ['name' => 'Українська', 'menu' => 'УКР', 'html' => 'uk-UA'],
        'ru-UA' => ['name' => 'Русский', 'menu' => 'РУС', 'html' => 'ru-UA'],
    ],

    'fallback_locale' => 'en-US',

    /*
    | Codes used before the locale migration. Only read to carry over a
    | language choice stored in an old browser session.
    */
    'legacy_locales' => [
        'en' => 'en-US',
        'pt' => 'pt-BR',
        'es' => 'es-419',
        'es-LATAM' => 'es-419',
        'uk' => 'uk-UA',
        'ru-RU' => 'ru-UA',
    ],

    /*
    | Gate 0. While closed, nothing can be moved to "released", so candidates
    | (anyone not signed in as staff) see an empty item pool.
    */
    'release_gate_open' => (bool) env('EXAMPREP_RELEASE_GATE_OPEN', false),

    /*
    | Mirror Mode locales (decision of Americo Silva, 2026-12-18): in these
    | languages the question and options are always shown in English, from the
    | English master, and only the explanations are in the chosen language. For
    | every item and domain, on the question, answer and timed screens. A full
    | translation's stem and options stay stored but are not shown.
    */
    'mirror_mode_locales' => ['uk-UA', 'ru-UA'],

    /*
    | IP decisions are entered only after the IP Clearance Authorization is
    | signed (it follows the final export). Until then the IP buttons are not
    | shown and no IP decision can be recorded, from the screen or the console.
    */
    'ip_authorization_signed' => (bool) env('EXAMPREP_IP_AUTHORIZATION_SIGNED', false),

    /*
    | Timed set: the same proportion as the current RBT exam (85 questions,
    | 75 scored and 10 unscored, in 90 minutes). The total time for a set is
    | round(questions x 5400 / 85) seconds: 10 questions 10:35, 25 26:28,
    | 50 52:56, 75 79:25, 85 90:00. There is no separate limit per question.
    | One timer covers the whole attempt, including reviewing answers; it
    | closes and submits at zero. Warnings at 15, 5 and 1 minutes left, only
    | those shorter than the set's total time.
    */
    'timed' => [
        'exam_questions' => 85,
        'exam_seconds' => 5400,
        'warnings_minutes' => [15, 5, 1],
    ],

    'learner_cookie' => 'flow_learner',
    'learner_cookie_days' => (int) env('EXAMPREP_LEARNER_COOKIE_DAYS', 365),

    'publisher' => env('EXAMPREP_PUBLISHER', 'AS Behavioral and Mental Health Services'),
    'author' => [
        'name' => env('EXAMPREP_AUTHOR_NAME', 'Americo Silva, MS, BCBA, IBA'),
        'credential' => env('EXAMPREP_AUTHOR_CREDENTIAL', 'BACB Certification No. 1-21-53901'),
    ],

    /*
    | Cloudflare Turnstile on the staff sign-in form. Leave empty to disable.
    */
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    /*
    | Item bank for domains A to E, imported on every deploy (idempotent).
    */
    'items_file' => database_path('data/items.json'),

    /*
    | Content batches imported by hand, one step at a time, with
    | pilot:import --batch=... --step=..., so the evidence can be recorded
    | between steps. Each step is one JSON file: step-N.json. A step file
    | holds either terminology packages or masters and language records.
    | "domain" is the domain whose items the evidence lists.
    */
    'pilot' => [
        'default' => 'ethics',
        'batches' => [
            'ethics' => [
                'label' => 'Ethics Pilot (domain F), all locales v2',
                'path' => database_path('data/ethics_pilot'),
                'domain' => 'F',
                'steps' => [3, 4, 5, 6],
            ],
            'domain-b' => [
                'label' => 'Domain B, batch 1, all locales v1',
                'path' => database_path('data/domain_b_batch1'),
                'domain' => 'B',
                'steps' => [1, 2, 3],
            ],
            // Step 2 (English masters) from v1, imported 2026-12-02: do not run it again.
            // Steps 1 (terminology) and 3 (approved translations) from v2.
            'domain-a' => [
                'label' => 'Domain A, batches 1 and 2, all locales (step 2 from v1, steps 1 and 3 from v2)',
                'path' => database_path('data/domain_a'),
                'domain' => 'A',
                'steps' => [1, 2, 3],
            ],
            // Apply after domain-a steps 1 and 3.
            'domain-a-a05-correction-v1' => [
                'label' => 'Domain A, A-05-001 uk-UA and ru-UA option C correction v1',
                'path' => database_path('data/domain_a_a05_correction_v1'),
                'domain' => 'A',
                'steps' => [1],
            ],
            // Fairness decisions of Yamile Diaz Yut on the 32 items of Domains F, A
            // and B (packet signed 2026-11-26).
            'fairness-f-a-b-v1' => [
                'label' => 'Fairness decisions on Domains F, A and B (Yamile Diaz Yut, 2026-11-26)',
                'path' => database_path('data/fairness_f_a_b_v1'),
                'domain' => null,
                'steps' => [1],
            ],
            // Domain C, batch 1: step 2 (English masters), step 3 (44 rationale-only
            // translations, Mirror Mode: stem and options blank on purpose, shown
            // in English). Steps 4 and 5 are items:retire and domain-c-fairness-v1.
            'domain-c' => [
                'label' => 'Domain C, batch 1, all locales v1',
                'path' => database_path('data/domain_c'),
                'domain' => 'C',
                'steps' => [2, 3],
            ],
            // Fairness decisions of Yamile Diaz Yut on Domain C (3 signed rounds).
            // Recorded after the Domain C items are imported.
            'domain-c-fairness-v1' => [
                'label' => 'Domain C fairness decisions (Yamile Diaz Yut, rounds 1 to 3)',
                'path' => database_path('data/domain_c_fairness_v1'),
                'domain' => 'C',
                'steps' => [1],
            ],
            // Corrections to existing language records: no masters, any domain.
            'ptbr-corrections-v1' => [
                'label' => 'pt-BR corrections and language approvals v1',
                'path' => database_path('data/ptbr_corrections_v1'),
                'domain' => null,
                'steps' => [1],
            ],
            // After ptbr-corrections-v1 (step 8 checks against the pt-BR records it made).
            // Ethics update v3 (Domain F): step 7 new English masters, step 8 pt-BR and
            // es-419 (pt-BR F-08-003 from Fix 1), step 9 source record revisions,
            // step 10 Yamile Diaz Yut's fairness decisions on the new masters (her two
            // signed re-review packets, 2026-12-10 and 2026-12-11), step 11 uk-UA and
            // ru-UA from v3.1.
            'ethics-update-v3' => [
                'label' => 'Ethics update v3 and v3.1 (Domain F rationales and source records)',
                'path' => database_path('data/ethics_update_v3'),
                'domain' => null,
                'steps' => [7, 8, 9, 10, 11],
            ],
            // English lock notes for 10 Domain F masters, from the signed lock records.
            'domain-f-lock-notes-v1' => [
                'label' => 'Domain F English lock notes, 10 items v1',
                'path' => database_path('data/domain_f_lock_notes_v1'),
                'domain' => 'F',
                'steps' => [1],
            ],
            // B-02-002 and B-03-003: cited standards corrected (BCBA, 2026-12-17), master
            // v1 → v2, candidate text unchanged; fairness and language records kept for
            // master v2 as carry-overs (signed approve-and-lock form of 2026-12-17).
            // Run after ethics-update-v3 step 9: this later signature then supersedes
            // the B-03-003 authority_source set there, and both stay in its history.
            'b-cited-standards-v1' => [
                'label' => 'B-02-002 and B-03-003 cited standards correction v1',
                'path' => database_path('data/b_cited_standards_v1'),
                'domain' => 'B',
                'steps' => [1],
            ],
            // Domain D, batch 1, all locales v2: step 2 (English masters), step 3 (28
            // rationale-only translations, Mirror Mode). Step 4 (retire D-01, D-02) is
            // already done. Step 5: Yamile Diaz Yut's fairness decisions from her signed
            // packets (D-02, D-07 so far; the others when their packets arrive).
            // No IP decision: D is outside the 43-item IP authorization.
            'domain-d' => [
                'label' => 'Domain D, batch 1, all locales v2',
                'path' => database_path('data/domain_d'),
                'domain' => 'D',
                'steps' => [2, 3, 5],
            ],
            // Domain D already imported: D-05 and D-07 source_standard written as "2.05"
            // and "2.07" (format only), master v1 → v2 with fairness and translations
            // kept. Dry run only until the BCBA decision is in the file. A staging that
            // imported the corrected file reports nothing to correct.
            // Domain E, batch 1: 4 English masters, 16 rationale-only translations (Mirror
            // Mode), Yamile Diaz Yut's fairness decisions. Step 4 (retire the 2 Domain E test
            // items) is done in staging with items:retire. Dry run first; the real run needs
            // the written authorization of the dry run.
            'domain-e' => [
                'label' => 'Domain E, batch 1, all locales v1',
                'path' => database_path('data/domain_e'),
                'domain' => 'E',
                'steps' => [2, 3, 5],
                // The 4 full_record_v1 fingerprints are recomputed with the claim and scope
                // of Flow_ExamPrep_DomainE_Batch1_Masters_LOCKED_2026-12-18.json. The real
                // import waits for the written authorization (write_authorization in the file).
                'requires_write_authorization' => true,
            ],
            'domain-d-format-v1' => [
                'label' => 'Domain D source_standard format correction v1 (D-05, D-07)',
                'path' => database_path('data/domain_d_format_v1'),
                'domain' => 'D',
                'steps' => [1],
            ],
            // BCBA content approvals as records: who decided (as on the signed form) and
            // who recorded them (--by). Step 1: Domain D and B-02-002/B-03-003 v3.1;
            // step 2: Domain F. Domain C waits for its signed records.
            'bcba-approvals-v1' => [
                'label' => 'BCBA content approvals v1 (decided by, recorded by)',
                'path' => database_path('data/bcba_approvals_v1'),
                'domain' => null,
                'steps' => [1, 2],
            ],
        ],
    ],

    /*
    | Controlled ABA terminology dictionary (flow_exam_prep_aba_terms), one
    | JSON file per import package. The locale set is frozen at Gate 0:
    | en-US, pt-BR, es-419, uk-UA, ru-UA (ru-RU is never valid). en-US is the
    | canonical source; other locales are "staging" until language review
    | is completed, then "approved".
    */
    'terminology' => [
        'path' => database_path('data/terminology'),

        // Allowed statuses per dictionary locale.
        'statuses' => [
            'en-US' => ['canonical'],
            'pt-BR' => ['staging', 'approved'],
            'es-419' => ['staging', 'approved'],
            'uk-UA' => ['staging', 'approved'],
            'ru-UA' => ['staging', 'approved'],
        ],

        // Keep these titles in English; a localized explanation may follow in parentheses.
        'bacb_titles' => [
            'RBT Supervisor',
            'RBT Requirements Coordinator',
            'RBT Test Content Outline',
            'RBT Initial Competency Assessment',
        ],
    ],
];
