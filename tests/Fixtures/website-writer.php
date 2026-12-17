<?php

/*
 * The other writer in the lock-order test (tests/LockOrderTest.php), in a process of its own so
 * that it really runs at the same time as the push. It writes one row as a server-side model write
 * does (`Syncable::writeSynced()` in the server role): in one transaction, the counter first, then
 * the row. A moment passes between the two, as when a host's transaction does other work.
 *
 * Arguments: a JSON object with the connection's `host`, `port`, `database`, `username`,
 * `password`, the row's `id`, and `writes`.
 *
 * Prints "ready", waits for a line on its input, writes, then prints a JSON object: `writes` done
 * and `deadlocks` met.
 */

const PAUSE_BETWEEN_COUNTER_AND_ROW_US = 2000;

/** MySQL's error number for a deadlock. */
const MYSQL_DEADLOCK = 1213;

$options = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$pdo = new PDO(
    "mysql:host={$options['host']};port={$options['port']};dbname={$options['database']}",
    $options['username'],
    $options['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

echo "ready\n";
fgets(STDIN);

$done = 0;
$deadlocks = 0;

for ($write = 1; $write <= $options['writes']; $write++) {
    try {
        $pdo->beginTransaction();
        $pdo->exec('update `sync_sequence` set `seq` = `seq` + 1');
        $seq = (int) $pdo->query('select `seq` from `sync_sequence`')->fetchColumn();
        usleep(PAUSE_BETWEEN_COUNTER_AND_ROW_US);
        $pdo->prepare('update `notes` set `title` = ?, `sync_seq` = ? where `id` = ?')->execute(["From the website {$write}", $seq, $options['id']]);
        $pdo->commit();
        $done++;
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ((int) ($exception->errorInfo[1] ?? 0) !== MYSQL_DEADLOCK) {
            throw $exception;
        }

        $deadlocks++;
    }
}

echo json_encode(['writes' => $done, 'deadlocks' => $deadlocks]), "\n";
