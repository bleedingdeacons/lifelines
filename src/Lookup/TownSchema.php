<?php

declare(strict_types=1);

namespace LifeLines\Lookup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns the custom lookup table: its name, creation, row count, and importing /
 * exporting the data as CSV.
 *
 * The table name is derived solely from $wpdb->prefix plus a literal suffix, so
 * it is always a trusted identifier. Column identifiers only ever come from the
 * Columns whitelist.
 */
final class TownSchema
{
    private const TABLE_SUFFIX = 'life_lines';

    /** Added to the table name while an import is loading, and while it is being swapped in. */
    private const IMPORT_SUFFIX = '_import';
    private const OLD_SUFFIX = '_old';

    /** Columns stored as numbers rather than quoted strings. */
    private const NUMERIC = ['ID', 'Latitude', 'Longitude', 'Easting', 'Northing'];

    /**
     * Escape character for all CSV I/O in this class.
     *
     * '' disables PHP's legacy backslash escaping, which is not part of
     * RFC 4180 and is not what Excel or Google Sheets emit. With the old
     * default, a quoted field ending in a backslash escaped its own closing
     * quote: the parser ran past the end of the record and merged the next
     * line into it, so two rows silently became one and a town was lost from
     * the import. It is also the PHP 9 default.
     *
     * Defined once, and used through readCsvRow()/writeCsvRow() below, because
     * import() and exportCsv() must agree — the export is meant to round-trip
     * back through the importer. Four separate call sites previously each
     * carried their own escape argument, which is exactly how they drifted.
     */
    private const CSV_ESCAPE = '';

    /**
     * Read one CSV record, or false at end of file.
     *
     * @param resource $handle
     * @return array<int, string|null>|false
     */
    private static function readCsvRow($handle): array|false
    {
        return fgetcsv($handle, 0, ',', '"', self::CSV_ESCAPE);
    }

    /**
     * Write one CSV record.
     *
     * @param resource          $handle
     * @param array<int, mixed> $fields
     */
    private static function writeCsvRow($handle, array $fields): void
    {
        fputcsv($handle, $fields, ',', '"', self::CSV_ESCAPE);
    }

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * Create (or migrate) the lookup table. This is the single source of truth
     * for the schema — imported CSVs carry data only. Uses InnoDB/utf8mb4, and
     * every column except the ID primary key is nullable so a CSV that omits a
     * column (or leaves cells blank) imports cleanly.
     */
    public static function install(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table           = self::tableName();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
  ID int NOT NULL,
  Place varchar(255) DEFAULT NULL,
  AA_Region varchar(50) DEFAULT NULL,
  Service_Name varchar(100) DEFAULT NULL,
  Number varchar(50) DEFAULT NULL,
  Open_Times varchar(25) DEFAULT NULL,
  County varchar(255) DEFAULT NULL,
  Country varchar(255) DEFAULT NULL,
  Postcode varchar(10) DEFAULT NULL,
  AreaCode varchar(10) DEFAULT NULL,
  GridRef varchar(10) DEFAULT NULL,
  Latitude decimal(10,5) DEFAULT NULL,
  Longitude decimal(10,5) DEFAULT NULL,
  Easting int DEFAULT NULL,
  Northing int DEFAULT NULL,
  Region varchar(255) DEFAULT NULL,
  Category varchar(255) DEFAULT NULL,
  PRIMARY KEY  (ID),
  KEY Place (Place),
  KEY Postcode (Postcode)
) $charset_collate;";

        dbDelta($sql);
    }

    public static function exists(): bool
    {
        global $wpdb;

        $table = self::tableName();
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        return $found === $table;
    }

    public static function count(): int
    {
        global $wpdb;

        if (!self::exists()) {
            return 0;
        }

        // Table name is a trusted identifier (prefix + literal).
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . self::tableName() . '`');
    }

    /**
     * Import a CSV file into the prefixed table, replacing any existing rows.
     *
     * The first row must be the column names (matched against the Columns
     * whitelist — unknown headers are ignored). Fields are parsed via
     * readCsvRow(), i.e. RFC 4180, so embedded commas, quotes and newlines
     * inside quoted values are handled correctly and a backslash is ordinary
     * data rather than an escape character — see CSV_ESCAPE.
     * If there is no ID column (or a blank ID cell) a sequential ID is assigned.
     * Rows are inserted in batches for speed; values are escaped via esc_sql.
     *
     * <b>All or nothing.</b> The file is loaded into a table of its own, which
     * takes the live one's place in a single RENAME only when every row went
     * in. A file that fails part-way, or has no rows, leaves the current data
     * as it was, and visitors never see a half-loaded table.
     *
     * @return array{ok:bool,inserted:int,errors:int,message:string}
     */
    public static function import(string $file): array
    {
        global $wpdb;

        if (!is_readable($file)) {
            return ['ok' => false, 'inserted' => 0, 'errors' => 0, 'message' => 'Data file not found: ' . $file];
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            return ['ok' => false, 'inserted' => 0, 'errors' => 0, 'message' => 'Could not open the file for reading.'];
        }

        $header = self::readCsvRow($handle);
        if (!is_array($header)) {
            fclose($handle);
            return ['ok' => false, 'inserted' => 0, 'errors' => 0, 'message' => 'The CSV file is empty.'];
        }

        // Map recognised column name -> its position in the CSV.
        $index = [];
        foreach ($header as $i => $name) {
            $name = ltrim(trim((string) $name), "\xEF\xBB\xBF"); // trim + strip UTF-8 BOM
            if (Columns::isValid($name)) {
                $index[$name] = $i;
            }
        }
        if ($index === []) {
            fclose($handle);
            return ['ok' => false, 'inserted' => 0, 'errors' => 0, 'message' => 'No recognised column headers were found. The first row must be the column names.'];
        }

        self::install();
        $live  = self::tableName();
        $table = $live . self::IMPORT_SUFFIX;

        // One may be left from an import that was cut short.
        $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');
        if ($wpdb->query("CREATE TABLE `$table` LIKE `$live`") === false) {
            fclose($handle);
            return self::notImported(0, 'Could not create a table to load the file into.');
        }

        $hasId       = isset($index['ID']);
        $insertCols  = array_keys($index);
        if (!$hasId) {
            array_unshift($insertCols, 'ID');
        }
        $colList = implode(', ', array_map(static fn (string $c): string => "`$c`", $insertCols));

        $inserted = 0;
        $errors   = 0;
        $autoId   = 0;
        /** @var list<string> $batch Filled by the loop below; the closure sees it by reference. */
        $batch    = [];

        $flush = static function () use (&$batch, &$inserted, &$errors, $wpdb, $table, $colList): void {
            if ($batch === []) {
                return;
            }
            $sql = "INSERT INTO `$table` ($colList) VALUES " . implode(',', $batch);
            $res = $wpdb->query($sql);
            if ($res === false) {
                $errors++;
            } else {
                $inserted += (int) $res;
            }
            $batch = [];
        };

        // escape: '' — see the note on the header read above.
        while (($row = self::readCsvRow($handle)) !== false) {
            // readCsvRow() returns array|false and the loop condition already
            // excluded false, so only the blank-line shape needs testing.
            if ($row === [null]) {
                continue; // blank line
            }

            $id = $hasId ? trim((string) ($row[$index['ID']] ?? '')) : '';
            if ($id === '' || !ctype_digit($id)) {
                $id = (string) (++$autoId);
            } else {
                $autoId = max($autoId, (int) $id);
            }

            $vals = [];
            foreach ($insertCols as $c) {
                if ($c === 'ID') {
                    $vals[] = (int) $id;
                    continue;
                }
                $raw = isset($index[$c]) ? trim((string) ($row[$index[$c]] ?? '')) : '';
                if ($raw === '') {
                    $vals[] = 'NULL';
                } elseif (in_array($c, self::NUMERIC, true)) {
                    $vals[] = is_numeric($raw) ? $raw : 'NULL';
                } else {
                    $vals[] = "'" . esc_sql($raw) . "'";
                }
            }

            $batch[] = '(' . implode(',', $vals) . ')';
            if (count($batch) >= 500) {
                $flush();
            }
        }
        $flush();
        fclose($handle);

        if ($errors > 0 || $inserted === 0) {
            $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');

            return self::notImported($errors, $errors > 0
                ? "Nothing was imported: some rows could not be saved ({$errors} batch error(s))."
                : 'Nothing was imported: the file has no rows below the column names.');
        }

        $old = $live . self::OLD_SUFFIX;
        $wpdb->query('DROP TABLE IF EXISTS `' . $old . '`');
        if ($wpdb->query("RENAME TABLE `$live` TO `$old`, `$table` TO `$live`") === false) {
            $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');

            return self::notImported(0, 'Nothing was imported: the new data could not be put in place.');
        }
        $wpdb->query('DROP TABLE IF EXISTS `' . $old . '`');

        return [
            'ok'       => true,
            'inserted' => $inserted,
            'errors'   => 0,
            'message'  => sprintf('Imported %d rows.', $inserted),
        ];
    }

    /**
     * An import that left the live table alone.
     *
     * @return array{ok:bool,inserted:int,errors:int,message:string}
     */
    private static function notImported(int $errors, string $reason): array
    {
        return ['ok' => false, 'inserted' => 0, 'errors' => $errors, 'message' => $reason . ' The current data has not been changed.'];
    }

    /**
     * Stream the whole table to the browser as a CSV download and exit.
     *
     * The header row is the column names; values are written with fputcsv, which
     * quotes any field containing a comma, quote or newline. Rows are streamed in
     * chunks so a large table doesn't have to be held in memory at once.
     *
     * Writes with escape: '' to match import()'s reader — this file is meant to
     * round-trip back through the importer, so both ends must agree that a
     * backslash is data rather than an escape character.
     */
    public static function exportCsv(): void
    {
        global $wpdb;

        $table   = self::tableName();
        $columns = Columns::keys();
        $colList = implode(', ', array_map(static fn (string $c): string => "`$c`", $columns));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="life_lines-' . gmdate('Ymd') . '.csv"');

        $out = fopen('php://output', 'w');

        // Nothing can be streamed if the output wrapper won't open. Bail
        // rather than letting fputcsv() fatal on a false handle — the headers
        // are already sent, so an empty download is the only graceful exit.
        if ($out === false) {
            exit;
        }

        self::writeCsvRow($out, $columns);

        $offset = 0;
        $chunk  = 2000;
        do {
            $rows = $wpdb->get_results(
                "SELECT $colList FROM `$table` ORDER BY `ID` LIMIT $chunk OFFSET $offset",
                ARRAY_A
            );
            foreach ((array) $rows as $row) {
                $line = [];
                foreach ($columns as $c) {
                    $line[] = $row[$c] ?? '';
                }
                self::writeCsvRow($out, $line);
            }
            $offset += $chunk;
        } while (is_array($rows) && count($rows) === $chunk);

        fclose($out);
        exit;
    }
}
