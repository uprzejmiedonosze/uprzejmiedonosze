<?PHP

namespace mcp;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server;

/**
 * "id — display name" pairs for every category, for the category enum's
 * description. Display names alone are ambiguous (duplicates exist, and 8
 * categories lack a `title`), so the int id stays the machine identifier —
 * but pairing each enum value with its name makes the dropdown readable.
 *
 * @param array<int, \Category> $categories
 */
function categoryNameList(array $categories): string {
    $pairs = [];
    foreach (ReportMcpTools::sortedCategoryIds($categories) as $id) {
        $category = $categories[$id];
        $name = $category->getTitle() ?: $category->getInformal();
        $pairs[] = "$id — $name";
    }
    return implode(', ', $pairs);
}

function buildServer(): Server {
    $tools = new ReportMcpTools();

    // Output schema: `status` is an enum of every known status (from
    // statuses.json); other fields pass through via additionalProperties.
    // Per-status meaning + transitions are in the server instructions, not here.
    global $STATUSES, $CATEGORIES, $EXTENSIONS;
    // Reused by the extensions enum and description below. buildServer() is
    // constructed for every MCP request, so avoid filtering/sorting it twice.
    $allowedExtensions = ReportMcpTools::allowedExtensions($EXTENSIONS ?? []);
    $reportSchema = [
        'type' => 'object',
        'properties' => [
            // Both fields are added by enrich(), keeping all report-returning
            // tools consistent with create_report_draft.
            'destination' => [
                'type' => 'string',
                'enum' => ['police', 'sm'],
                'description' => 'The authority the report is (or will be) addressed to.',
            ],
            'destinationOptions' => [
                'type' => 'object',
                'description' => 'Once a recipient has been resolved: both options (sm / police) '
                    . 'the web editor would show, pre-resolved.',
            ],
            'id' => ['type' => 'string'],
            'status' => [
                'type' => 'string',
                'enum' => array_keys($STATUSES ?? []),
                'description' => 'Current report status id; see the status legend in the '
                    . 'server instructions for what each id means and its allowed transitions.',
            ],
            // This report's category, expanded in the returned data by enrich().
            'categoryInfo' => [
                'type' => 'object',
                'description' => 'The violation category: title, formal wording, legal '
                    . 'basis (law), fine amount in PLN and demerit points.',
            ],
            // The recipient authority, resolved from smCity by enrich().
            'recipientInfo' => [
                'type' => 'object',
                'description' => 'The authority the report is addressed to (resolved from '
                    . 'smCity): name, address, email, and whether it is police.',
            ],
        ],
        'additionalProperties' => true,
    ];
    $listSchema = [
        'type' => 'object',
        'properties' => ['reports' => ['type' => 'array', 'items' => $reportSchema]],
        'additionalProperties' => true,
    ];

    // Input filter for list_reports: the two special values plus any status.
    $listInputSchema = [
        'type' => 'object',
        'properties' => [
            'status' => [
                'type' => 'string',
                'enum' => array_merge(['all', 'active', 'allWithDrafts', 'sendable'], array_keys($STATUSES ?? [])),
                'default' => 'all',
                'description' => 'Which reports to return: "all" (excludes drafts), '
                    . '"active" (like all, without archived), "allWithDrafts", "sendable" (ready to be sent), or a specific status id.',
            ],
            'search' => [
                'type' => 'string',
                'default' => '',
                'description' => 'Optional text to match (case-insensitive): plate, report '
                    . 'number, address, date (d.mm.yyyy), comments, category or recipient name.',
            ],
            'limit' => [
                'type' => 'integer',
                'default' => 50,
                'minimum' => 1,
                'maximum' => ReportMcpTools::LIST_MAX,
                'description' => 'Page size (max ' . ReportMcpTools::LIST_MAX . '); page with offset.',
            ],
            'offset' => [
                'type' => 'integer',
                'default' => 0,
                'minimum' => 0,
                'description' => 'Number of matching reports to skip, for paging.',
            ],
        ],
        'additionalProperties' => false,
    ];

    // check_plate: a plain plate string in, counts (+ history once shared) out.
    $checkPlateInputSchema = [
        'type' => 'object',
        'properties' => [
            'plateId' => [
                'type' => 'string',
                'description' => 'The licence plate to check, e.g. "WA12345".',
            ],
        ],
        'required' => ['plateId'],
        'additionalProperties' => false,
    ];
    $checkPlateOutputSchema = [
        'type' => 'object',
        'properties' => [
            'plateId' => ['type' => 'string'],
            'appsCnt' => [
                'type' => 'integer',
                'description' => 'Number of reports (any user) filed for this plate.',
            ],
            'usersCnt' => [
                'type' => 'integer',
                'description' => 'Number of distinct users who filed a report for this plate.',
            ],
            'yearsCnt' => [
                'type' => 'integer',
                'description' => 'Number of distinct calendar years (by violation date) in which the plate was reported.',
            ],
            'rarity' => [
                'type' => 'object',
                'description' => 'Repeat-offender rarity tier (UD Pro Bestiary), from usersCnt: none (0), egg (1), '
                    . 'common (2), rare (3-4), epic (5-6), legendary (7+).',
                'properties' => [
                    'id' => ['type' => 'string', 'enum' => ['none', 'egg', 'common', 'rare', 'epic', 'legendary']],
                    'label' => ['type' => 'string'],
                ],
            ],
            'ancient' => [
                'type' => 'boolean',
                'description' => 'True when the plate was reported in at least 4 different years.',
            ],
            'sharedHistory' => [
                'type' => 'boolean',
                'description' => 'True once the plate has at least 2 reports from at least 2 '
                    . 'different users — the same threshold the public plate page uses before '
                    . 'showing other users\' reports. When false, `reports` only lists the '
                    . 'current user\'s own reports for this plate, even though appsCnt/usersCnt '
                    . 'reflect everyone.',
            ],
            'reports' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => array_keys($STATUSES ?? [])],
                        'statusLabel' => ['type' => 'string'],
                        'categoryInfo' => ['type' => 'object'],
                        'recipient' => ['type' => 'object'],
                        'isOwn' => [
                            'type' => 'boolean',
                            'description' => 'True for the current user\'s own report; other '
                                . 'users\' reports never carry reportId/number/caseNumber or '
                                . 'any identifying info.',
                        ],
                        'reportId' => ['type' => 'string'],
                        'number' => ['type' => 'string'],
                        'caseNumber' => ['type' => 'string'],
                    ],
                    'additionalProperties' => true,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    // Full status legend (id — label — meaning; allowed transitions) for the
    // server instructions, and a recordable-outcomes list for the update tool.
    // Both derive from statuses.json so they stay in sync with the domain.
    $recordable = array_column(ReportStatus::cases(), 'value');
    $meanings = array_map(function ($id) use ($STATUSES) {
        $status = $STATUSES[$id] ?? null;
        $label = $status?->name ?? $id;
        $meaning = $status?->action ?? ($status?->comment ?? '');
        return "$id — $label" . ($meaning !== '' ? " ($meaning)" : '');
    }, $recordable);
    $statusLegend = implode("\n", array_map(function ($id, $status) {
        $label = $status->name ?? $id;
        $meaning = $status->action ?? ($status->comment ?? '');
        $next = implode(', ', array_values($status->allowed ?? []));
        return "- $id — $label" . ($meaning !== '' ? " ($meaning)" : '')
            . ($next !== '' ? "; may become: $next" : '');
    }, array_keys($STATUSES ?? []), array_values($STATUSES ?? [])));
    $statusDescription = 'The outcome to record. A report can only move to certain statuses '
        . 'from its current one (see the status legend in the server instructions); an invalid '
        . 'transition is rejected with an explanatory error. '
        . 'Values: ' . implode('; ', $meanings) . '.';

    // Input for update_report_status. additionalProperties:false so unknown
    // fields (e.g. a `comment`/`note` the client hoped to persist) are rejected
    // rather than silently accepted and dropped — this tool only sets status.
    $updateInputSchema = [
        'type' => 'object',
        'properties' => [
            'reportId' => [
                'type' => 'string',
                'description' => 'The report id.',
            ],
            'status' => [
                'type' => 'string',
                'enum' => $recordable,
                'description' => $statusDescription,
            ],
        ],
        'required' => ['reportId', 'status'],
        'additionalProperties' => false,
    ];

    // Input for set_report_notes. Both annotations are private to the user and
    // never sent to the authorities; at least one must be provided.
    $notesInputSchema = [
        'type' => 'object',
        'properties' => [
            'reportId' => [
                'type' => 'string',
                'description' => 'The report id.',
            ],
            'caseNumber' => [
                'type' => 'string',
                'description' => 'Authority (city guard / police) case number, e.g. "RSOW 123/24". '
                    . 'Private to the user; not sent to anyone.',
            ],
            'privateNote' => [
                'type' => 'string',
                'description' => 'A free-text private note. Private to the user; not sent to anyone.',
            ],
        ],
        'required' => ['reportId'],
        'additionalProperties' => false,
    ];

    $categoriesOutputSchema = [
        'type' => 'object',
        'properties' => ['categories' => ['type' => 'array', 'items' => ['type' => 'object']]],
        'additionalProperties' => true,
    ];

    // Input for create_report_draft — every field optional (an empty draft is
    // valid); the human completes it via the returned editUrl.
    $createInputSchema = [
        'type' => 'object',
        'properties' => [
            'category' => [
                'type' => 'integer',
                // Valid ids come from categories.json (data, not code), so the
                // enum is generated dynamically — no static list to drift.
                // Keys are JSON strings ("8", "18"…), sorted numerically so the
                // enum and its description read in the same stable order as
                // list_categories — then cast to match the declared integer
                // type (a string-typed enum would be rejected/ignored by JSON
                // Schema validators).
                'enum' => array_map('intval', ReportMcpTools::sortedCategoryIds($CATEGORIES ?? [])),
                'description' => 'Violation category id — the violation type: '
                    . categoryNameList($CATEGORIES ?? [])
                    . '. See list_categories for the full definitions.',
            ],
            'extensions' => [
                'type' => 'array',
                'items' => [
                    'type' => 'integer',
                    'enum' => array_map('intval', array_keys($allowedExtensions)),
                ],
                'description' => 'Additional violations stacked on the primary category — the same '
                    . 'set the web editor offers: '
                    . ReportMcpTools::extensionNameList($allowedExtensions),
            ],
            'witness' => [
                'type' => 'boolean',
                'description' => 'Whether the reporter witnessed the moment of parking itself '
                    . '(the web form\'s witness checkbox). When false, the sent text states the '
                    . 'reporter was not a witness of the parking moment.',
            ],
            'destination' => [
                'type' => 'string',
                'enum' => ['police', 'sm'],
                'description' => 'The authority the draft is addressed to: the local city guard '
                    . '(sm) or the police (police). Defaults to the user\'s saved preference.',
            ],
            'plateId' => ['type' => 'string', 'description' => 'Licence plate, e.g. "ZS1234A".'],
            'description' => ['type' => 'string', 'description' => 'Free-text description of the violation.'],
            'address' => ['type' => 'string', 'description' => 'Street address where it happened, kept as the '
                . 'display address. If lat/lng are also given they must resolve to roughly the same place '
                . '(within ~500 m) or the call is rejected — send address alone, or lat/lng alone, not a '
                . 'mismatched pair. Address-only is forward-geocoded to obtain the pin, and needs a locality '
                . '("street, city"); a bare street without a city cannot be geocoded.'],
            'lat' => ['type' => 'number', 'description' => 'Latitude. Location precedence: explicit lat/lng '
                . '(if both given) beat the car photo\'s EXIF GPS (used only when lat and lng are both omitted), '
                . 'which beats forward-geocoding address. Coordinates drive the pin, the structured address '
                . 'fields (city/district/postcode/…), and the resolved recipient authority.'],
            'lng' => ['type' => 'number', 'description' => 'Longitude. See lat for location precedence.'],
            'datetime' => ['type' => 'string', 'description' => 'When it happened, ISO 8601 local time (e.g. 2026-01-08T14:30:00); any timezone offset is ignored.'],
            'carImage' => ['type' => 'string', 'description' => 'Optional vehicle/plate photo as a base64 data URI '
                . '(JPEG/PNG, ≤ 2 MB of decoded image bytes — the data URI string itself is ~33% larger); runs '
                . 'plate recognition. Its EXIF GPS location is also used to fill in lat/lng, but only when both '
                . 'are otherwise omitted — see lat.'],
            'contextImage' => ['type' => 'string', 'description' => 'Optional wider-scene photo as a base64 data URI '
                . '(JPEG/PNG, ≤ 2 MB of decoded image bytes — the data URI string itself is ~33% larger).'],
            'thirdImage' => ['type' => 'string', 'description' => 'Optional third photo as a base64 data URI '
                . '(JPEG/PNG, ≤ 2 MB of decoded image bytes — the data URI string itself is ~33% larger).'],
        ],
        'additionalProperties' => false,
    ];
    $createOutputSchema = [
        'type' => 'object',
        'properties' => [
            'report' => $reportSchema,
            'editUrl' => [
                'type' => 'string',
                'description' => 'Open this to review the draft, add anything that is missing '
                    . '(e.g. photos), and send the report.',
            ],
            'photoQuota' => [
                'type' => 'object',
                'description' => 'The user\'s rolling quota of unique processed photos: used, limit '
                    . '(null = unlimited), remaining, windowDays, resetsAt (unix ts), tier.',
            ],
        ],
        'additionalProperties' => true,
    ];

    return Server::builder()
        ->setServerInfo(
            'Uprzejmie Donoszę',
            '0.1.0',
            'Odczyt Twoich zgłoszeń w serwisie Uprzejmie Donoszę.'
        )
        ->setInstructions(
            'Browse the signed-in user\'s reports (zgłoszenia) with list_reports, '
            . 'fetch one with get_report, record the authority\'s response with '
            . 'update_report_status, and save a private case number or note with '
            . 'set_report_notes. Use list_categories to see the violation types, and '
            . 'create_report_draft to start a new report — it creates a draft the user must '
            . 'open (editUrl) to review and send; the server cannot send reports itself. '
            . 'Photos may be supplied via the API and are processed like web uploads; a carImage '
            . '(plate recognition) counts against a per-user limit of unique photos per 30 days '
            . '(re-sending the same photo is free) — when it is exhausted the call fails, so tell the user instead of retrying; '
            . 'anything missing the user adds in the editor. '
            . 'Each report has a `status` id (see the legend below) and a categoryInfo object '
            . '(the violation type, its formal wording and legal basis). Use the Polish status '
            . 'labels when talking to the user, and only set a status the current one is '
            . 'allowed to move to. '
            . 'To check whether a plate has been reported before — without creating anything — '
            . 'use check_plate rather than create_report_draft; below its sharedHistory '
            . 'threshold it only shows the current user\'s own matching reports.'
            . "\n\nStatus legend (id — label — meaning; allowed transitions):\n" . $statusLegend
        )
        ->setSession(new McpMemcacheSessionStore())
        ->addTool(
            [$tools, 'listReports'],
            'list_reports',
            description: 'List the signed-in user\'s reports (zgłoszenia), newest first, '
                . 'one page at a time (use offset to page; search to find specific ones).',
            annotations: new ToolAnnotations(
                readOnlyHint: true,
                idempotentHint: true,
                openWorldHint: false
            ),
            inputSchema: $listInputSchema,
            outputSchema: $listSchema
        )
        ->addTool(
            [$tools, 'getReport'],
            'get_report',
            description: 'Fetch one of the signed-in user\'s reports by its id.',
            annotations: new ToolAnnotations(
                readOnlyHint: true,
                idempotentHint: true,
                openWorldHint: false
            ),
            outputSchema: $reportSchema
        )
        ->addTool(
            [$tools, 'checkPlate'],
            'check_plate',
            description: 'Check how many times a licence plate has been reported, without '
                . 'creating a draft or report as a side effect. Always returns appsCnt/usersCnt; '
                . 'the per-report history is only included once the plate is shared by at least '
                . '2 users across at least 2 reports (sharedHistory) — below that, only the '
                . 'signed-in user\'s own matching reports are listed.',
            annotations: new ToolAnnotations(
                readOnlyHint: true,
                idempotentHint: true,
                openWorldHint: false
            ),
            inputSchema: $checkPlateInputSchema,
            outputSchema: $checkPlateOutputSchema
        )
        ->addTool(
            [$tools, 'updateReportStatus'],
            'update_report_status',
            description: 'Update the status of one of the signed-in user\'s reports, e.g. to '
                . 'record the authority\'s response. Requires the reports:status:write scope.',
            annotations: new ToolAnnotations(
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: false
            ),
            inputSchema: $updateInputSchema,
            outputSchema: $reportSchema
        )
        ->addTool(
            [$tools, 'setReportNotes'],
            'set_report_notes',
            description: 'Set private annotations on one of the signed-in user\'s reports: the '
                . 'authority case number and/or a free-text note. Both are private to the user '
                . 'and never sent to anyone. Requires the reports:notes:write scope.',
            annotations: new ToolAnnotations(
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: true,
                openWorldHint: false
            ),
            inputSchema: $notesInputSchema,
            outputSchema: $reportSchema
        )
        ->addTool(
            [$tools, 'listCategories'],
            'list_categories',
            description: 'List the violation categories (id, title, formal wording, legal basis, '
                . 'fine, demerit points) — pick one for create_report_draft or to interpret a '
                . 'report\'s category number.',
            annotations: new ToolAnnotations(
                readOnlyHint: true,
                idempotentHint: true,
                openWorldHint: false
            ),
            outputSchema: $categoriesOutputSchema
        )
        ->addTool(
            [$tools, 'createReportDraft'],
            'create_report_draft',
            description: 'Create a new DRAFT report for the signed-in user, pre-filled from the '
                . 'given fields. The draft is NOT sent automatically: a human must open the '
                . 'returned editUrl to review it (and add any photos that weren\'t supplied) '
                . 'before sending. Requires the reports:create scope. The optional photo fields '
                . 'travel inside this single request, so at the documented maximum (three 2 MB '
                . 'photos) the JSON-RPC body is ~8.5 MB — well within the server request-body '
                . 'limit (~10 MB), but clients that compress photos should budget for that '
                . 'total, not 3 × 2 MB of raw JSON.',
            annotations: new ToolAnnotations(
                readOnlyHint: false,
                destructiveHint: false,
                idempotentHint: false,
                // A car image is run through plate recognition, which calls an
                // external ALPR service — an open-world interaction.
                openWorldHint: true
            ),
            inputSchema: $createInputSchema,
            outputSchema: $createOutputSchema
        )
        ->build();
}
