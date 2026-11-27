# Importing Flexcube report files from the `eke_dailyflexcubereports` share

This guide explains how lord-app picks up the daily **BALANCES PER CUSTOMER** `.txt` file from the Flexcube reports share and loads it into MySQL. It then gives you a template for building an importer for a different report file.

---

## 1. The big picture

```
Windows share (//10.32.1.49/eke_dailyflexcubereports)
        │  mounted on the Linux server as
        ▼
/mnt/eke_dailyflexcubereports/2026/Nov/21/Kenya.zip   (or a Kenya/ folder)
        │
        │ 1. Find the right day's folder               ImportDailyBalancesZipCommand
        │ 2. Copy / unzip the .txt files to local disk ImportBalancesCommand
        │ 3. Clean the messy text into tidy rows       BalanceFileImporter
        │ 4. Bulk-load into a temporary table          BalanceFileImporter
        │ 5. Validate and move into the real table     BalanceFileImporter
        ▼
MySQL: customer_balances  (+ customer_balance_rejects, uploaded_files)
```

| File | Job |
|---|---|
| [config/reports.php](../config/reports.php) | Where the share is mounted (`base_dir`) and which country folder to use |
| [routes/console.php](../routes/console.php) | Runs the import every weekday at 07:30 (Nairobi time) |
| [ImportDailyBalancesZipCommand.php](../app/Console/Commands/Finance/ImportDailyBalancesZipCommand.php) | Works out the date, finds the folder, retries if the file isn't there yet, sends status emails, then runs the reports |
| [ImportBalancesCommand.php](../app/Console/Commands/Finance/ImportBalancesCommand.php) | Takes a folder or `.zip`, copies or extracts the `.txt` files to local disk, and runs the importer on each one |
| [BalanceFileImporter.php](../app/Services/Finance/BalanceFileImporter.php) | Parses one file and writes it to the database |

---

## 2. What's on the share

The folders follow this pattern:

```
/mnt/eke_dailyflexcubereports/
└── 2026/
    └── Nov/            ← the month folder's case varies (Nov / NOV / nov)
        └── 21/         ← day, no leading zero
            ├── Kenya.zip
            └── Kenya/  ← sometimes a plain folder instead of a zip
                └── BALANCES PER CUSTOMER_v1_txt_21.11.2026.txt
```

The file is **tab-separated**, but it's messy:

- It has a title line (`BALANCES PER CUSTOMER`) and a header line (`Branch Code ...`) that we skip.
- Long account descriptions sometimes **wrap onto the next line**, so one record can span 2–3 physical lines.
- Numbers can contain commas (`1,234,567.89`).

The columns we keep:

| # | Column |
|---|---|
| 0 | Branch code (`P22` or `834`) |
| 1 | Customer account number |
| 2 | CIF |
| 3 | Account description (can wrap) |
| 4 | Currency (3 letters, e.g. `KES`) |
| 5 | ACY available balance |
| 6 | ACY current balance |
| 7 | LCY current balance |
| 8 | Dr GL |
| 9 | Cr GL |

---

## 3. Step by step

### Step 0: Mount the share (one-off server setup)

The server sees the Windows share as a normal folder through a CIFS mount. Keep the login in a root-only credentials file, not in the command:

```bash
# credentials file (readable by root only)
sudo bash -c 'cat > /etc/cifs-eke.cred <<EOF
username=YOUR_USER
password=YOUR_PASSWORD
EOF'
sudo chmod 600 /etc/cifs-eke.cred

# mount it
sudo mkdir -p /mnt/eke_dailyflexcubereports
sudo mount -t cifs //10.32.1.49/eke_dailyflexcubereports /mnt/eke_dailyflexcubereports \
  -o credentials=/etc/cifs-eke.cred,vers=3.0,uid=0,gid=0,file_mode=0755,dir_mode=0755,soft

# check it worked
ls -lh /mnt/eke_dailyflexcubereports
```

When the password changes, update the credentials file and remount (`sudo umount -l ...` then `sudo mount -a` if it's in `/etc/fstab`).

### Step 1: Put the path in config, not in code

```php
// config/reports.php
'balances' => [
    'base_dir'       => '/mnt/eke_dailyflexcubereports',
    'country_folder' => 'Kenya',
],
```

Read it with `config('reports.balances.base_dir')`. If the mount ever moves, you only change this one place.

### Step 2: Work out which folder to look in

Flexcube produces the previous business day's file, so on Monday we look for Friday's.

```php
private function previousBusinessDay(Carbon $date): Carbon
{
    $target = $date->copy()->subDay();
    while ($target->isWeekend()) {
        $target->subDay();
    }
    return $target;
}
```

Then build the path. The month folder's case isn't consistent, so we match it case-insensitively. We accept either `Kenya.zip` or a `Kenya/` folder:

```php
private function resolvePath(Carbon $date): ?string
{
    $base    = rtrim(config('reports.balances.base_dir'), '/');
    $country = config('reports.balances.country_folder', 'Kenya');

    $yearDir = "{$base}/{$date->format('Y')}";
    if (!is_dir($yearDir)) return null;

    // "Nov" might be "NOV" or "nov" on the share
    $month = collect(scandir($yearDir))
        ->first(fn ($e) => strcasecmp($e, $date->format('M')) === 0);
    if (!$month) return null;

    $dayDir = "{$yearDir}/{$month}/{$date->format('j')}";   // j = day without leading zero

    if (file_exists("{$dayDir}/{$country}.zip")) return "{$dayDir}/{$country}.zip";
    if (is_dir("{$dayDir}/{$country}"))          return "{$dayDir}/{$country}";
    return null;
}
```

If it returns `null`, the file hasn't landed yet. The real command waits 30 minutes and tries again, up to 4 times, and emails a status update each time.

### Step 3: Copy to local disk before reading

**Don't parse files directly off the network share.** CIFS mounts can stall partway through a read. Copy (or unzip) the files to `storage/app/tmp/` first, with a retry:

```php
private function copyWithRetry(string $source, string $dest, int $maxAttempts = 3): void
{
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        if (@copy($source, $dest)) return;
        if ($attempt === $maxAttempts) {
            throw new \RuntimeException("Failed to copy {$source}");
        }
        sleep(5);
    }
}
```

For a zip, copy the `.zip` locally, then extract only the files you want:

```php
$zip = new \ZipArchive();
$zip->open($localZipPath);

for ($i = 0; $i < $zip->numFiles; $i++) {
    $entry = $zip->getNameIndex($i);
    $name  = basename($entry);

    if (str_ends_with(strtolower($name), '.txt')
        && str_contains(strtolower($name), 'balances per customer')) {
        file_put_contents("{$destDir}/{$name}", $zip->getFromIndex($i));
    }
}
$zip->close();
```

Delete the temp folder in a `finally` block when you're done.

### Step 4: Don't import the same file twice

Hash the file and record it in the `uploaded_files` table. If the same hash is already marked `imported`, skip the file:

```php
$checksum = hash_file('sha256', $filePath);

$status = DB::table('uploaded_files')
    ->where('file_type', 'balances')
    ->where('checksum', $checksum)
    ->value('status');

if ($status === 'imported' && !$force) {
    return; // already done
}

DB::table('uploaded_files')->updateOrInsert(
    ['file_type' => 'balances', 'checksum' => $checksum],
    ['original_name' => basename($filePath), 'file_date' => $fileDate,
     'status' => 'importing', 'updated_at' => now(), 'created_at' => now()]
);
```

At the end, set `status` to `imported` (or to `failed` with the error message). This also gives you an audit trail of every file that was loaded.

**Getting the date:** take it from the filename (`21.11.2026`). If that fails, fall back to the folder path (`/2026/Nov/21/`):

```php
if (preg_match('/(\d{2})\.(\d{2})\.(\d{4})/', basename($filePath), $m)) {
    $fileDate = Carbon::createFromDate($m[3], $m[2], $m[1])->toDateString();
}
```

### Step 5: Clean the file into one tidy line per record

This is the trickiest part. We stream the file line by line (so it never has to fit in memory) and rebuild broken records:

```php
$in  = new SplFileObject($filePath);
$out = fopen($tmp, 'wb');
$buffer = '';

while (!$in->eof()) {
    $line = rtrim((string) $in->fgets(), "\r\n");

    // skip junk
    if ($line === '' || str_contains($line, 'BALANCES PER CUSTOMER')
        || str_starts_with($line, 'Branch Code')) {
        continue;
    }

    if ($buffer === '') {
        $buffer = $line;                                    // start a record
    } elseif (preg_match('/^([A-Za-z]\d+|\d+)\t/', $line)) {
        $buffer = $line;                                    // new record: drop the broken one
    } else {
        $buffer .= str_starts_with($line, "\t") ? $line     // continuation of the columns
                                                : ' ' . ltrim($line); // wrapped description
    }

    $row = $this->normalizeRow($buffer);  // returns null until the record is complete
    if ($row !== null) {
        fwrite($out, $row . "\n");
        $buffer = '';
    }
}
fclose($out);
```

`normalizeRow()` uses the **currency column as an anchor**. It finds the first 3-capital-letter token after the description. Everything between column 3 and the currency is the description, and the 5 columns after the currency are the balances and GLs. If those 5 aren't there yet, the record isn't complete, so it returns `null` and keeps reading.

### Step 6: Bulk-load with `LOAD DATA LOCAL INFILE`

Inserting a few hundred thousand rows one by one is slow. MySQL can load the cleaned file in one go. We load into a **temporary table** first. A temporary table is private to this DB connection and disappears on its own, so parallel workers never get in each other's way:

```php
$stage = 'tmp_bal_' . getmypid();

DB::statement("CREATE TEMPORARY TABLE `{$stage}` (
    branch_code VARCHAR(20), cust_ac_no VARCHAR(50), cif VARCHAR(30),
    ac_desc VARCHAR(255), currency VARCHAR(3),
    acy_avl_raw VARCHAR(30), acy_cur_raw VARCHAR(30), lcy_cur_raw VARCHAR(30),
    dr_gl VARCHAR(20), cr_gl VARCHAR(20)
)");

$file = DB::connection()->getPdo()->quote($tmp);

DB::statement("
    LOAD DATA LOCAL INFILE {$file}
    INTO TABLE `{$stage}`
    CHARACTER SET utf8mb4
    FIELDS TERMINATED BY '\t'
    LINES  TERMINATED BY '\n'
    (@b, @ac, @cif, @desc, @ccy, @avl, @cur, @lcy, @dr, @cr)
    SET branch_code = NULLIF(TRIM(@b), ''),
        cust_ac_no  = NULLIF(TRIM(@ac), ''),
        cif         = NULLIF(TRIM(@cif), ''),
        ac_desc     = NULLIF(TRIM(@desc), ''),
        currency    = NULLIF(TRIM(@ccy), ''),
        acy_avl_raw = NULLIF(TRIM(@avl), ''),
        acy_cur_raw = NULLIF(TRIM(@cur), ''),
        lcy_cur_raw = NULLIF(TRIM(@lcy), ''),
        dr_gl       = NULLIF(TRIM(@dr), ''),
        cr_gl       = NULLIF(TRIM(@cr), '')
");
```

> **This must be switched on in two places:**
> - Laravel: `Mysql::ATTR_LOCAL_INFILE => true` in the `mysql` options in [config/database.php](../config/database.php) (already done in this project).
> - MySQL server: `SET GLOBAL local_infile = 1;` (or `local_infile=1` in `my.cnf`).
>
> If you get *"Loading local data is disabled"*, one of these two is missing.

### Step 7: Validate and move into the real table, in one transaction

Everything below runs inside one transaction, so a failure leaves the real table untouched:

```php
DB::beginTransaction();

// a) re-import? remove this file's old rows first
DB::table('customer_balances')->where('uploaded_file_id', $fileId)->delete();

// b) bad rows go to a rejects table (not silently lost)
DB::statement("
    INSERT INTO customer_balance_rejects (uploaded_file_id, balance_date, reason, created_at)
    SELECT ?, ?, 'missing_keys', NOW() FROM `{$stage}`
    WHERE cust_ac_no IS NULL OR currency IS NULL OR branch_code IS NULL
", [$fileId, $fileDate]);

// c) good rows: strip commas, cast to numbers, insert
DB::statement("
    INSERT INTO customer_balances (uploaded_file_id, balance_date, branch_code, cust_ac_no, cif,
                                   currency, acy_balance, lcy_balance, created_at, updated_at)
    SELECT ?, ?, branch_code, cust_ac_no, cif, currency,
           CAST(REPLACE(COALESCE(acy_cur_raw, acy_avl_raw, '0'), ',', '') AS DECIMAL(20,2)),
           CAST(REPLACE(COALESCE(lcy_cur_raw,
                  IF(currency = 'KES', COALESCE(acy_cur_raw, acy_avl_raw), '0')), ',', '') AS DECIMAL(20,2)),
           NOW(), NOW()
    FROM `{$stage}`
    WHERE cust_ac_no IS NOT NULL AND currency IS NOT NULL AND branch_code IS NOT NULL
", [$fileId, $fileDate]);

$inserted = DB::selectOne('SELECT ROW_COUNT() AS c')->c;

DB::table('uploaded_files')->where('id', $fileId)->update(['status' => 'imported']);
DB::commit();
```

(The real code also sends negative-balance rows to the rejects table. See [BalanceFileImporter.php:329-371](../app/Services/Finance/BalanceFileImporter.php#L329-L371).)

Wrap it in `try / catch`. On error, `DB::rollBack()`, mark the file `failed` with the message, and re-throw.

### Step 8: Wrap it in an Artisan command and schedule it

```php
// routes/console.php
Schedule::command('finance:import-daily-balances')
    ->weekdays()
    ->timezone('Africa/Nairobi')
    ->at('7:30')
    ->withoutOverlapping(180)   // never run two imports at once
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/balances-pipeline.log'));
```

The server's cron must run `php artisan schedule:run` every minute for the schedule to fire.

---

## 4. Running it by hand

```bash
# full daily pipeline for a specific date (find → import → reports)
php artisan finance:import-daily-balances --date=2026-11-21

# just import, from a zip or a folder on the share
php artisan import:balances "/mnt/eke_dailyflexcubereports/2026/Nov/21/Kenya.zip"
php artisan import:balances "/mnt/eke_dailyflexcubereports/2026/Nov/21/Kenya"

# re-import a file that's already been imported
php artisan import:balances "/mnt/.../Kenya.zip" --force

# fail-safe if the share is flaky: copy locally first, then import the local folder
mkdir -p /tmp/balances_20261121
rsync -ah --progress "/mnt/eke_dailyflexcubereports/2026/Nov/21/Kenya/BALANCES PER CUSTOMER_v1_txt_21.11.2026.txt" /tmp/balances_20261121/
php artisan import:balances /tmp/balances_20261121
```

---

## 5. Build your own importer (template)

Say you want to import a different file from the same share, for example `MY REPORT_21.11.2026.txt`, into a table `my_report_rows`. You need four things.

### 5.1 Config

```php
// config/reports.php
'my_report' => [
    'base_dir'       => '/mnt/eke_dailyflexcubereports',
    'country_folder' => 'Kenya',
    'file_match'     => 'my report',   // lowercase text the filename must contain
],
```

### 5.2 Migration

```php
Schema::create('my_report_rows', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('uploaded_file_id')->index();
    $t->date('report_date')->index();
    $t->string('account_no', 50)->index();
    $t->string('cif', 30)->nullable()->index();
    $t->decimal('amount', 20, 2)->default(0);
    $t->timestamps();
});
```

### 5.3 The service (parses one file)

```php
<?php

namespace App\Services\Finance;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SplFileObject;

class MyReportImporter
{
    /** @return int rows inserted */
    public function import(string $filePath, bool $force = false): int
    {
        $checksum = hash_file('sha256', $filePath);
        $date     = $this->dateFromName($filePath);

        // 1. skip if already imported
        $status = DB::table('uploaded_files')
            ->where(['file_type' => 'my_report', 'checksum' => $checksum])
            ->value('status');
        if ($status === 'imported' && !$force) {
            return 0;
        }

        DB::table('uploaded_files')->updateOrInsert(
            ['file_type' => 'my_report', 'checksum' => $checksum],
            ['original_name' => basename($filePath), 'file_date' => $date,
             'stored_path' => $filePath, 'status' => 'importing',
             'created_at' => now(), 'updated_at' => now()]
        );
        $fileId = DB::table('uploaded_files')
            ->where(['file_type' => 'my_report', 'checksum' => $checksum])->value('id');

        // 2. clean the file into a temp file (one tidy line per record)
        $tmp = $this->clean($filePath);

        try {
            // 3. bulk-load into a private temp table
            DB::statement('CREATE TEMPORARY TABLE tmp_my_report (
                account_no VARCHAR(50), cif VARCHAR(30), amount_raw VARCHAR(30))');

            $q = DB::connection()->getPdo()->quote($tmp);
            DB::statement("
                LOAD DATA LOCAL INFILE {$q} INTO TABLE tmp_my_report
                FIELDS TERMINATED BY '\\t' LINES TERMINATED BY '\\n'
                (@ac, @cif, @amt)
                SET account_no = NULLIF(TRIM(@ac), ''),
                    cif        = NULLIF(TRIM(@cif), ''),
                    amount_raw = NULLIF(TRIM(@amt), '')
            ");

            // 4. move into the real table, all-or-nothing
            DB::beginTransaction();
            DB::table('my_report_rows')->where('uploaded_file_id', $fileId)->delete();

            DB::statement("
                INSERT INTO my_report_rows (uploaded_file_id, report_date, account_no, cif, amount, created_at, updated_at)
                SELECT ?, ?, account_no, cif,
                       CAST(REPLACE(COALESCE(amount_raw, '0'), ',', '') AS DECIMAL(20,2)),
                       NOW(), NOW()
                FROM tmp_my_report
                WHERE account_no IS NOT NULL
            ", [$fileId, $date]);
            $inserted = (int) DB::selectOne('SELECT ROW_COUNT() AS c')->c;

            DB::table('uploaded_files')->where('id', $fileId)
                ->update(['status' => 'imported', 'error' => null, 'updated_at' => now()]);
            DB::commit();

            return $inserted;
        } catch (\Throwable $e) {
            try { DB::rollBack(); } catch (\Throwable) {}
            DB::table('uploaded_files')->where('id', $fileId)
                ->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 1000)]);
            throw $e;
        } finally {
            @unlink($tmp);
            try { DB::statement('DROP TEMPORARY TABLE IF EXISTS tmp_my_report'); } catch (\Throwable) {}
        }
    }

    /** Strip headers/blank lines and keep only the columns we want. */
    private function clean(string $filePath): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'myrep_');
        $out = fopen($tmp, 'wb');
        $in  = new SplFileObject($filePath);

        while (!$in->eof()) {
            $line = rtrim((string) $in->fgets(), "\r\n");
            if ($line === '' || stripos($line, 'MY REPORT') !== false) continue;   // title
            if (str_starts_with($line, 'Account'))                    continue;   // header

            $cols = explode("\t", $line);
            if (count($cols) < 3) continue;                            // not a data row

            // pick the columns you need, in the order your temp table expects
            fwrite($out, implode("\t", [trim($cols[0]), trim($cols[1]), trim($cols[2])]) . "\n");
        }

        fclose($out);
        return $tmp;
    }

    private function dateFromName(string $filePath): string
    {
        return preg_match('/(\d{2})\.(\d{2})\.(\d{4})/', basename($filePath), $m)
            ? Carbon::createFromDate((int) $m[3], (int) $m[2], (int) $m[1])->toDateString()
            : now()->toDateString();
    }
}
```

> If your file has records that wrap onto several lines (like the balances file), replace `clean()` with the buffer-and-anchor approach from **Step 5**.

### 5.4 The command (finds the file, copies it locally, calls the service)

```php
<?php

namespace App\Console\Commands\Finance;

use App\Services\Finance\MyReportImporter;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ImportMyReportCommand extends Command
{
    protected $signature = 'import:my-report
        {--date= : YYYY-MM-DD, defaults to the previous business day}
        {--force : Re-import even if already imported}';

    protected $description = 'Import MY REPORT txt from the Flexcube share';

    public function handle(MyReportImporter $importer): int
    {
        $date = $this->option('date')
            ? Carbon::parse($this->option('date'))
            : $this->previousBusinessDay(now('Africa/Nairobi'));

        $dir = $this->findDayFolder($date);
        if (!$dir) {
            $this->error("No folder for {$date->toDateString()} yet.");
            return self::FAILURE;
        }

        $match = config('reports.my_report.file_match');
        $files = array_filter(
            glob("{$dir}/*.txt") ?: [],
            fn ($f) => str_contains(strtolower(basename($f)), $match)
        );

        if (!$files) {
            $this->warn("No matching files in {$dir}");
            return self::SUCCESS;
        }

        $localDir = storage_path('app/tmp/myrep_' . date('YmdHis'));
        @mkdir($localDir, 0755, true);

        try {
            foreach ($files as $remote) {
                $local = $localDir . '/' . basename($remote);
                copy($remote, $local);                 // read from local disk, not the share
                $rows = $importer->import($local, (bool) $this->option('force'));
                $this->info(basename($remote) . ": {$rows} rows");
            }
        } finally {
            array_map('unlink', glob("{$localDir}/*") ?: []);
            @rmdir($localDir);
        }

        return self::SUCCESS;
    }

    private function previousBusinessDay(Carbon $d): Carbon
    {
        $d = $d->copy()->subDay();
        while ($d->isWeekend()) $d->subDay();
        return $d;
    }

    private function findDayFolder(Carbon $date): ?string
    {
        $base    = rtrim(config('reports.my_report.base_dir'), '/');
        $country = config('reports.my_report.country_folder');
        $yearDir = "{$base}/{$date->format('Y')}";
        if (!is_dir($yearDir)) return null;

        $month = collect(scandir($yearDir))
            ->first(fn ($e) => strcasecmp($e, $date->format('M')) === 0);
        $dir = $month ? "{$yearDir}/{$month}/{$date->format('j')}/{$country}" : null;

        return $dir && is_dir($dir) ? $dir : null;
    }
}
```

(If your file arrives inside `Kenya.zip`, reuse the zip-extract code from **Step 3**.)

### 5.5 Schedule it

```php
// routes/console.php
Schedule::command('import:my-report')
    ->weekdays()->timezone('Africa/Nairobi')->at('08:00')
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/my-report.log'));
```

---

## 6. Checklist and common problems

| Problem | Likely cause / fix |
|---|---|
| `ls /mnt/eke_dailyflexcubereports` is empty or hangs | Mount dropped or the password changed. Update the credentials file and remount. |
| "Loading local data is disabled" | Turn on `local_infile` on the MySQL server **and** `ATTR_LOCAL_INFILE` in `config/database.php`. |
| Import says 0 rows but the file is there | The checksum is already marked `imported`. Use `--force`. |
| Folder not found although it exists | Month case (`NOV` vs `Nov`) or a leading zero on the day (`05` vs `5`). Match loosely. |
| Rows look shifted or wrong | The record wrapped across lines, so use the buffer-and-anchor parsing (Step 5). Check `customer_balance_rejects`. |
| Import is slow or fails halfway | You're reading straight off the share. Copy to local disk first (Step 3). |
| Wrong date on rows | The filename has no `DD.MM.YYYY`. Make sure the folder-path fallback matches your layout. |

**Rules of thumb**

1. Keep paths in config.
2. Copy files to local disk before reading them.
3. Use a checksum so the same file is never imported twice.
4. Load into a temp table, then insert into the real table inside a transaction.
5. Send bad rows to a rejects table so nothing disappears silently.
6. Log the outcome (status in `uploaded_files`, and a status email or log file).
