<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('NOTELY_INTERNAL')) {
    http_response_code(403);
    exit;
}

// Card 43: a syllabus upload becomes an import job that only its owner can read.
// Card 47: the student's reviewed events from a job are saved to their schedule.
// Card 127: import-extract reads a job with the Gemini API (syllabus-ai.php).
// Card 172: event-delete removes one of the student's own saved events.
// Card 141: event-save creates a hand-made event, or edits one of the student's own (imported ones in place).
// Needs notes.php for recordId() and isoTime().
const IMPORT_READ_ROUTES = ['import-job', 'events'];
const IMPORT_ROUTES = [...IMPORT_READ_ROUTES, 'syllabus-upload', 'import-confirm', 'import-extract', 'event-delete', 'event-save'];
const EVENT_KINDS = ['lecture', 'recitation', 'lab', 'assignment', 'quiz', 'exam', 'deadline', 'other'];
const MAX_IMPORTED_EVENTS = 200;
// Each weekly class is saved as one row per meeting, so a semester adds far more rows than due dates do.
const MAX_SAVED_EVENTS = 600;
// Hand-made events are typed one at a time, so far fewer fit in a semester than imported meetings.
const MAX_MANUAL_EVENTS = 500;
const EVENT_COLUMNS = 'id, course_id, title, kind, event_date, event_time, location, description, repeat_rule, series_id, source, import_job_id';
const IMPORT_CONFIRM_MAX_BODY = 1024 * 1024;
const SYLLABUS_MAX_BYTES = 20 * 1024 * 1024;
// A 20 MB file is 27962028 characters of base64, plus room for the JSON fields around it.
const SYLLABUS_MAX_BASE64 = 27962028;
const SYLLABUS_MAX_BODY = SYLLABUS_MAX_BASE64 + 4096;
const SYLLABUS_TYPES = ['pdf', 'docx', 'txt', 'md', 'jpg', 'png', 'webp'];
const SYLLABUS_TYPE_ERROR = 'Choose a PDF, DOCX, TXT, Markdown, or supported image file.';
const SYLLABUS_SIZE_ERROR = 'Choose a file smaller than 20 MB.';
const IMPORT_COLUMNS = 'id, kind, course_id, file_name, file_type, file_size, state, events, created_at';

// Returns [file name, type, bytes], or throws the message the upload window shows. The order and
// wording match the browser's check (src/services/repositories.ts). The contents are checked against
// the name, because a file named .pdf may be anything. The file is only ever stored as data, read as
// text, or sent to the AI reader; it is never run, written to disk, or served back to a browser.
function syllabusFile(array $input): array
{
    $name = $input['fileName'] ?? null;
    if (!is_string($name) || !preg_match('//u', $name) || preg_match(INVISIBLE_PATTERN, $name)
        || trimEdges($name) === '' || characterCount($name) > 255) {
        throw new HttpError(422, 'Choose a file with a name of 1 to 255 characters.');
    }
    $type = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $type = $type === 'jpeg' ? 'jpg' : $type;
    if (!in_array($type, SYLLABUS_TYPES, true)) {
        throw new HttpError(422, SYLLABUS_TYPE_ERROR);
    }
    $content = $input['content'] ?? null;
    if (!is_string($content)) {
        throw new HttpError(422, 'Complete all required fields.');
    }
    if (strlen($content) > SYLLABUS_MAX_BASE64) {
        throw new HttpError(422, SYLLABUS_SIZE_ERROR);
    }
    $bytes = base64_decode($content, true);
    if ($bytes === false) {
        throw new HttpError(422, 'This file could not be read. Please choose it again.');
    }
    if (strlen($bytes) > SYLLABUS_MAX_BYTES) {
        throw new HttpError(422, SYLLABUS_SIZE_ERROR);
    }
    if ($bytes === '') {
        throw new HttpError(422, 'This file is empty. Please choose another.');
    }
    $zip = $type === 'docx' ? zipDirectory($bytes) : null;
    $image = in_array($type, ['jpg', 'png', 'webp'], true) ? @getimagesizefromstring($bytes) : false;
    $matches = match ($type) {
        // A PDF starts with its header and ends with the end-of-file marker.
        'pdf' => str_contains(substr($bytes, 0, 1024), '%PDF-') && str_contains(substr($bytes, -2048), '%%EOF'),
        // A Word document is a zip that holds the document itself; one with macros is refused.
        'docx' => isset($zip['[Content_Types].xml'], $zip['word/document.xml']) && !isset($zip['word/vbaProject.bin'])
            && !($zip['word/document.xml']['flags'] & 1),
        // The image header must parse as the named format, not just start like it.
        'jpg' => ($image[2] ?? 0) === IMAGETYPE_JPEG,
        'png' => ($image[2] ?? 0) === IMAGETYPE_PNG,
        'webp' => ($image[2] ?? 0) === IMAGETYPE_WEBP,
        // Text in any encoding is fine; a NUL byte means it is really a binary file.
        default => !str_contains($bytes, "\0"),
    };
    if (!$matches) {
        throw new HttpError(422, SYLLABUS_TYPE_ERROR);
    }
    return [trimEdges($name), $type, $bytes];
}

// Lists a zip's files from its central directory as name => [flags, method, compressed, local], or
// returns null when the bytes aren't a readable zip. The class servers may lack the zip extension.
function zipDirectory(string $bytes): ?array
{
    $end = strrpos($bytes, "PK\x05\x06");
    $directory = $end === false || strlen($bytes) < $end + 22 ? false : unpack('vcount/x4/Voffset', $bytes, $end + 10);
    // A real Word document has a few dozen files; thousands means something else.
    if (!$directory || $directory['count'] > 5000) {
        return null;
    }
    $entries = [];
    $at = $directory['offset'];
    for ($i = 0; $i < $directory['count']; $i++) {
        if (substr($bytes, $at, 4) !== "PK\x01\x02" || strlen($bytes) < $at + 46) {
            return null;
        }
        $entry = unpack('vflags/vmethod/x8/Vcompressed/x4/vname/vextra/vcomment/x8/Vlocal', $bytes, $at + 8);
        $entries[substr($bytes, $at + 46, $entry['name'])] = $entry;
        $at += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
    }
    return $entries;
}

function importJson(array $row): array
{
    $read = $row['events'] === null ? [] : json_decode($row['events'], true, 8, JSON_THROW_ON_ERROR);
    // Older jobs saved only a list of events.
    $read = array_is_list($read) ? ['events' => $read] : $read;
    return [
        'id' => (string) $row['id'],
        'kind' => $row['kind'],
        'courseId' => $row['course_id'],
        'name' => $row['file_name'],
        'type' => $row['file_type'],
        'size' => (int) $row['file_size'],
        'state' => $row['state'],
        'isSyllabus' => $read['isSyllabus'] ?? true,
        'meetings' => $read['meetings'] ?? [],
        'noClassDates' => $read['noClassDates'] ?? [],
        'events' => $read['events'] ?? [],
        'createdAt' => isoTime($row['created_at']),
    ];
}

function ownedImport(PDO $db, array $user, string $id, bool $lock = false): array
{
    // Another student's upload looks missing, so its existence isn't revealed.
    $row = query($db, 'SELECT ' . IMPORT_COLUMNS . ' FROM notely_import_jobs WHERE id = ? AND owner_user_id = ?'
        . ($lock ? ' FOR UPDATE' : ''), [$id, $user['id']])->fetch();
    if (!$row) {
        throw new HttpError(404, 'This upload could not be found.');
    }
    return importJson($row);
}

// Courses live in the browser, so the server only checks the ID's shape; events are always the caller's own.
function courseId(mixed $value, string $message): string
{
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value)) {
        throw new HttpError(422, $message);
    }
    return $value;
}

// Returns [title, kind, date, time or null, location, series or null] for each reviewed event, or
// throws the message to show. Rows that share a series number are the meetings of one weekly class.
function reviewedEvents(mixed $events): array
{
    if (!is_array($events) || !array_is_list($events) || count($events) < 1 || count($events) > MAX_SAVED_EVENTS) {
        throw new HttpError(422, 'Choose 1 to ' . MAX_SAVED_EVENTS . ' events to add.');
    }
    return array_map(static function (mixed $event): array {
        $event = $event instanceof stdClass ? (array) $event : (is_array($event) ? $event : []);
        $title = is_string($event['title'] ?? null) && preg_match('//u', $event['title']) ? trimEdges($event['title']) : '';
        $date = is_string($event['date'] ?? null) ? $event['date'] : '';
        if ($title === '' || $date === '') {
            throw new HttpError(422, 'Give every event a title and a date.');
        }
        if (characterCount($title) > 255 || preg_match(INVISIBLE_PATTERN, $title)) {
            throw new HttpError(422, 'Keep each event title to 255 visible characters.');
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || (int) $parts[1] < 2000 || (int) $parts[1] > 2100
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new HttpError(422, 'Choose a real date for every event.');
        }
        $kind = $event['kind'] ?? 'other';
        if (!in_array($kind, EVENT_KINDS, true)) {
            throw new HttpError(422, 'Choose a valid event type.');
        }
        $time = $event['time'] ?? '';
        if (!is_string($time) || ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time))) {
            throw new HttpError(422, 'Use a 24-hour time like 10:00.');
        }
        $location = $event['location'] ?? '';
        if (!is_string($location) || !preg_match('//u', $location) || characterCount($location) > 120 || preg_match(INVISIBLE_PATTERN, $location)) {
            throw new HttpError(422, 'Keep each location to 120 visible characters.');
        }
        $series = $event['series'] ?? null;
        if ($series !== null && (!is_int($series) || $series < 0 || $series > 999)) {
            throw new HttpError(422, 'Choose a valid class series.');
        }
        return [$title, $kind, $date, $time === '' ? null : $time . ':00', trimEdges($location), $series];
    }, $events);
}

function eventJson(array $row): array
{
    $event = [
        'id' => (string) $row['id'],
        'courseId' => $row['course_id'],
        'title' => $row['title'],
        'kind' => $row['kind'],
        'date' => $row['event_date'],
        'time' => $row['event_time'] === null ? '' : substr($row['event_time'], 0, 5),
        'location' => $row['location'],
        'description' => $row['description'],
        'source' => $row['source'],
        'importJobId' => $row['import_job_id'] === null ? null : (string) $row['import_job_id'],
        'seriesId' => $row['series_id'],
    ];

    if (($row['added_by_id'] ?? null) !== null && ($row['added_by_name'] ?? null) !== null) {
        $event['addedBy'] = [
            'id' => (string) $row['added_by_id'],
            'name' => $row['added_by_name'],
        ];
    }

    if ($row['repeat_rule'] !== null) {
        $event['repeat'] = json_decode(
            $row['repeat_rule'],
            true,
            8,
            JSON_THROW_ON_ERROR,
        );
    }

    return $event;
}

// A weekly repeat: every 1 or 2 weeks on the chosen days (0 is Sunday) until a date within a year of the start.
function repeatRule(mixed $value, string $date): ?string
{
    if ($value === null) return null;
    $rule = $value instanceof stdClass ? (array) $value : $value;
    if (!is_array($rule)) throw new HttpError(422, 'Choose 1 or 2 weeks, at least one day, and an end date within a year of the start.');
    $days = $rule['days'] ?? null;
    $until = $rule['until'] ?? null;
    if (!in_array($rule['every'] ?? null, [1, 2], true) || !is_array($days) || !array_is_list($days)
        || count($days) < 1 || count($days) > 7 || count(array_unique($days)) !== count($days)
        || array_filter($days, fn ($d) => !is_int($d) || $d < 0 || $d > 6) || !realDate($until)
        || $until < $date || $until > (new DateTimeImmutable($date))->modify('+1 year')->format('Y-m-d')) {
        throw new HttpError(422, 'Choose 1 or 2 weeks, at least one day, and an end date within a year of the start.');
    }
    return json_encode(['every' => $rule['every'], 'days' => $days, 'until' => $until], JSON_THROW_ON_ERROR);
}

// Reads a job's file into weekly classes and dated events to review. Every API read is capped per student
// and for the whole app each day, and $send replaces the live API in tests so they never use it.
function extractImport(PDO $db, array $config, array $user, array $input, ?callable $send = null): array
{
    $id = recordId($input['id'] ?? null, 'Choose a valid upload.');
    $year = $input['year'] ?? (int) gmdate('Y');
    if (!is_int($year) || $year < 2000 || $year > 2100) {
        throw new HttpError(422, 'Choose a valid course year.');
    }
    $job = ownedImport($db, $user, $id);
    if (in_array($job['state'], ['review', 'completed'], true)) {
        return ['job' => $job];
    }
    // A class uploads the same syllabus many times, so a file that was read once is free after that.
    // Only this term's reads by this reader are reused: dates without years depend on the course year, and
    // an older reader's reply has a different shape.
    $readerKey = SYLLABUS_READER_VERSION . ':' . $year;
    $read = query($db, 'SELECT other.events FROM notely_import_jobs mine
        JOIN notely_import_jobs other ON other.file_sha256 = mine.file_sha256 AND other.events IS NOT NULL
            AND other.reader_key = ? AND other.updated_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 180 DAY)
        WHERE mine.id = ? LIMIT 1', [$readerKey, $id])->fetchColumn();
    if ($read === false) {
        // Claiming the job first means a double click can't pay for two reads of one file. A claim left
        // by a request the server killed mid-read expires after 5 minutes; the new time makes taking it
        // over count as a change, since the state stays 'processing'.
        $claim = query($db, "UPDATE notely_import_jobs SET state = 'processing', updated_at = UTC_TIMESTAMP() WHERE id = ? AND (state IN ('queued', 'failed')
            OR (state = 'processing' AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)))", [$id]);
        if ($claim->rowCount() !== 1) {
            throw new HttpError(409, 'This file is already being read. Please wait a moment.');
        }
        try {
            $send ??= liveGemini($config);
            $perStudent = (int) ($config['ai_user_daily_limit'] ?? 10);
            rateLimit($db, $config, 'syllabus-ai', (string) $user['id'], $perStudent, 86400,
                "You can read $perStudent syllabi automatically each day. Try again tomorrow.");
            rateLimit($db, $config, 'syllabus-ai', 'everyone', (int) ($config['ai_daily_limit'] ?? 50), 86400,
                'Automatic reading has reached its limit for today. Try again tomorrow.');
            $content = query($db, 'SELECT content FROM notely_import_jobs WHERE id = ?', [$id])->fetchColumn();
            if (!is_string($content)) {
                throw new HttpError(422, 'This upload expired. Please choose the file again.');
            }
            set_time_limit(320);
            $read = json_encode(readSyllabusWithAi($config, $send, $job['type'], $content, $year),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (Throwable $error) {
            query($db, "UPDATE notely_import_jobs SET state = 'failed' WHERE id = ?", [$id]);
            throw $error;
        }
    }
    query($db, "UPDATE notely_import_jobs SET state = 'review', events = ?, reader_key = ?, content = NULL WHERE id = ?", [$read, $readerKey, $id]);
    return ['job' => ownedImport($db, $user, $id)];
}

function importAction(PDO $db, array $config, array $session, string $route, array $input): array
{
    if ($route === 'import-confirm') {
        $events = reviewedEvents($input['events'] ?? null);
        // Locking the account and the job makes a repeated or concurrent confirm add nothing twice.
        $db->beginTransaction();
        $user = requireUser($db, $session, true);
        $job = ownedImport($db, $user, recordId($input['id'] ?? null, 'Choose a valid upload.'), true);
        $course = courseId($input['courseId'] ?? $job['courseId'], 'Choose a course for this syllabus.');
        refuseSharedCourse($db, (string) $user['id'], $course, missing: 'Choose a course for this syllabus.');
        $created = 0;
        $skipped = 0;
        if ($job['state'] !== 'completed') {
            // Uploading a syllabus again must not double the schedule, so an event the course already has is skipped.
            $saved = [];
            foreach (query($db, 'SELECT title, event_date, event_time, series_id FROM notely_events WHERE owner_user_id = ? AND course_id = ?', [$user['id'], $course]) as $row) {
                $saved["{$row['title']}\n{$row['event_date']}\n{$row['event_time']}"] = (string) $row['series_id'];
            }
            // New meetings of a class that's already here, such as from a later end date, join its series, so
            // deleting the class still removes all of it.
            $joined = [];
            foreach ($events as [$title, , $date, $time, , $series]) {
                if ($series !== null && ($saved["$title\n$date\n$time"] ?? '') !== '') {
                    $joined[$series] ??= $saved["$title\n$date\n$time"];
                }
            }
            foreach ($events as [$title, $kind, $date, $time, $location, $series]) {
                $key = "$title\n$date\n$time";
                if (isset($saved[$key])) {
                    $skipped++;
                    continue;
                }
                $saved[$key] = '';
                query($db, "INSERT INTO notely_events (owner_user_id, course_id, title, kind, event_date, event_time, location, series_id, source, import_job_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'imported', ?)",
                    [$user['id'], $course, $title, $kind, $date, $time, $location, $series === null ? null : ($joined[$series] ?? "{$job['id']}-$series"), $job['id']]);
                $created++;
            }
            // The file is no longer needed once its events are in the schedule.
            query($db, "UPDATE notely_import_jobs SET state = 'completed', content = NULL WHERE id = ?", [$job['id']]);
        }
        $db->commit();
        return ['created' => $created, 'skipped' => $skipped];
    }
    $user = requireUser($db, $session);
    if ($route === 'import-extract') {
        return extractImport($db, $config, $user, $input);
    }
    if ($route === 'import-job') {
        return ['job' => ownedImport($db, $user, recordId($_GET['id'] ?? null, 'Choose a valid upload.'))];
    }
    if ($route === 'events') {
        $course = $_GET['courseId'] ?? '';
        $filter = $course === '' ? '' : ' AND e.course_id = ?';
        $values = $course === ''
            ? [$user['id']]
            : [$user['id'], courseId($course, 'Choose a valid course.')];

        $columns = implode(
            ', ',
            array_map(
                fn ($c) => 'e.' . trim($c),
                explode(',', EVENT_COLUMNS),
            ),
        );

        $rows = query(
            $db,
            "SELECT $columns,
                    added.id AS added_by_id,
                    added.name AS added_by_name
            FROM notely_events e
            LEFT JOIN notely_users added
            ON added.id = e.created_by_user_id
            AND e.created_by_user_id <> e.owner_user_id
            WHERE e.owner_user_id = ?" .
                $filter .
                ' ORDER BY e.event_date, e.event_time, e.id',
            $values,
        )->fetchAll();

        return [
            'events' => [
                ...array_map('eventJson', $rows),
                ...sharedEvents(
                    $db,
                    (string) $user['id'],
                    $course === '' ? '' : $values[1],
                ),
            ],
        ];
    }
    if ($route === 'event-save') {
        // An empty courseId is a Personal event (the event window's "Personal" choice).
        $course = ($input['courseId'] ?? null) === ''
            ? ''
            : courseId(
                $input['courseId'] ?? null,
                'Choose a course for this event.',
            );

        [$title, $kind, $date, $time, $location] =
            reviewedEvents([$input])[0];

        $description = $input['description'] ?? '';

        if (
            !is_string($description)
            || !preg_match('//u', $description)
            || characterCount($description) > 2000
            || preg_match(
                INVISIBLE_PATTERN,
                preg_replace('/[\r\n\t]/', '', $description),
            )
        ) {
            throw new HttpError(
                422,
                'Keep each description to 2000 visible characters.',
            );
        }

        $repeat = repeatRule(
            $input['repeat'] ?? null,
            $date,
        );

        $id = isset($input['id'])
            ? recordId(
                $input['id'],
                'Choose a valid event.',
            )
            : null;

        rateLimit(
            $db,
            $config,
            'data-write',
            (string) $session['user_id'],
            1000,
        );

        $db->beginTransaction();

        $user = requireUser(
            $db,
            $session,
            true,
        );

        $me = (string) $user['id'];

        // Own courses return null. A shared course only returns its owner
        // when this classmate has edit access; viewers get 403.
        $sharedOwner = refuseSharedCourse(
            $db,
            $me,
            $course,
            true,
            'Choose a course for this event.',
        );

        $ownerId = $sharedOwner ?? $me;

        if ($id === null) {
            $count = (int) query(
                $db,
                "SELECT COUNT(*)
                FROM notely_events
                WHERE owner_user_id = ?
                AND source = 'manual'",
                [$ownerId],
            )->fetchColumn();

            if ($count >= MAX_MANUAL_EVENTS) {
                throw new HttpError(
                    422,
                    'You can add at most '
                        . MAX_MANUAL_EVENTS
                        . ' events of your own.',
                );
            }

            query(
                $db,
                "INSERT INTO notely_events
                (
                    owner_user_id,
                    created_by_user_id,
                    course_id,
                    title,
                    kind,
                    event_date,
                    event_time,
                    location,
                    description,
                    repeat_rule,
                    source
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'manual')",
                [
                    $ownerId,
                    $sharedOwner === null ? null : $me,
                    $course,
                    $title,
                    $kind,
                    $date,
                    $time,
                    $location,
                    $description,
                    $repeat,
                ],
            );

            $id = (string) $db->lastInsertId();

            http_response_code(201);
        } elseif ($sharedOwner !== null) {
            // An editor may only update an event on the shared course
            // that granted the edit permission.
            $updated = query(
                $db,
                'UPDATE notely_events
                SET title = ?,
                    kind = ?,
                    event_date = ?,
                    event_time = ?,
                    location = ?,
                    description = ?,
                    repeat_rule = ?
                WHERE id = ?
                AND owner_user_id = ?
                AND course_id = ?',
                [
                    $title,
                    $kind,
                    $date,
                    $time,
                    $location,
                    $description,
                    $repeat,
                    $id,
                    $ownerId,
                    $course,
                ],
            )->rowCount();

            if (
                $updated === 0
                && !query(
                    $db,
                    'SELECT 1
                    FROM notely_events
                    WHERE id = ?
                    AND owner_user_id = ?
                    AND course_id = ?',
                    [$id, $ownerId, $course],
                )->fetchColumn()
            ) {
                throw new HttpError(
                    404,
                    'This event could not be found.',
                );
            }
        } else {
            // Owners keep the existing behavior, including moving an
            // event between courses they own.
            $updated = query(
                $db,
                'UPDATE notely_events
                SET course_id = ?,
                    title = ?,
                    kind = ?,
                    event_date = ?,
                    event_time = ?,
                    location = ?,
                    description = ?,
                    repeat_rule = ?
                WHERE id = ?
                AND owner_user_id = ?',
                [
                    $course,
                    $title,
                    $kind,
                    $date,
                    $time,
                    $location,
                    $description,
                    $repeat,
                    $id,
                    $me,
                ],
            )->rowCount();

            if (
                $updated === 0
                && !query(
                    $db,
                    'SELECT 1
                    FROM notely_events
                    WHERE id = ?
                    AND owner_user_id = ?',
                    [$id, $me],
                )->fetchColumn()
            ) {
                throw new HttpError(
                    404,
                    'This event could not be found.',
                );
            }
        }

        $row = query(
            $db,
            'SELECT e.' .
                str_replace(', ', ', e.', EVENT_COLUMNS) .
                ',
                added.id AS added_by_id,
                added.name AS added_by_name
            FROM notely_events e
            LEFT JOIN notely_users added
            ON added.id = e.created_by_user_id
            AND e.created_by_user_id <> e.owner_user_id
            WHERE e.id = ?',
            [$id],
        )->fetch();

        $db->commit();

        return [
            'event' => eventJson($row),
        ];
    }
    if ($route === 'event-delete') {
        $id = recordId($input['id'] ?? null, 'Choose a valid event.');
        // "series": true removes every meeting of a weekly class; an event outside a series is just itself.
        $series = ($input['series'] ?? false) === true
            ? query($db, 'SELECT series_id FROM notely_events WHERE id = ? AND owner_user_id = ?', [$id, $user['id']])->fetchColumn() : null;
        // Another student's event gets the same answer as a missing one, so IDs can't be probed.
        $deleted = (is_string($series)
            ? query($db, 'DELETE FROM notely_events WHERE series_id = ? AND owner_user_id = ?', [$series, $user['id']])
            : query($db, 'DELETE FROM notely_events WHERE id = ? AND owner_user_id = ?', [$id, $user['id']]))->rowCount();
        if ($deleted === 0) {
            throw new HttpError(404, 'This event could not be found.');
        }
        return ['event' => ['id' => $id]];
    }
    // Each upload can store up to 20 MB, so one account can't fill the shared database.
    rateLimit($db, $config, 'syllabus-upload', (string) $user['id'], 20);
    $course = courseId($input['courseId'] ?? null, 'Choose a course for this syllabus.');
    refuseSharedCourse($db, (string) $user['id'], $course, missing: 'Choose a course for this syllabus.');
    [$name, $type, $bytes] = syllabusFile($input);
    $insert = $db->prepare('INSERT INTO notely_import_jobs
        (owner_user_id, course_id, file_name, file_type, file_size, file_sha256, content) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ([$user['id'], $course, $name, $type, strlen($bytes), hash('sha256', $bytes)] as $i => $value) {
        $insert->bindValue($i + 1, $value);
    }
    $insert->bindValue(7, $bytes, PDO::PARAM_LOB);
    $insert->execute();
    http_response_code(201);
    return ['job' => ownedImport($db, $user, (string) $db->lastInsertId())];
}
