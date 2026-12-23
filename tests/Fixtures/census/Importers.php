<?php
namespace Fixtures\Census;

/**
 * E-83 census golden corpus: two feed importers sharing one statement
 * run (open → query → fetchAll → count → notice), one repeated ≥6-char
 * SELECT string, one repeated 3-entry result-array literal, and the
 * shared Logger::notice callee called with a DIFFERING constant second
 * argument — the call-sequence census's arg_diff witness. Both mined
 * run and literal buckets reach support 2 on a single tiny file, so
 * every census table in the snapshot fits one reviewable screen
 * (once-193, items 3.1/3.5/3.3).
 */
function importUserFeed($handle)
{
    // E-83 span pad 01 - comments never enter the canonical AST
    $connection = Connection::open($handle);
    $rows = $connection->query('SELECT id, name FROM users')->fetchAll();
    $report = ['ok' => true, 'rows' => 0, 'errors' => 0];
    $report['rows'] = count($rows);
    Logger::notice('import completed', ['feed' => 'users']);
    return $report;
}

function importOrderFeed($handle)
{
    // E-83 span pad 01 - comments never enter the canonical AST
    $connection = Connection::open($handle);
    $rows = $connection->query('SELECT id, name FROM users')->fetchAll();
    $report = ['ok' => true, 'rows' => 0, 'errors' => 0];
    $report['rows'] = count($rows);
    Logger::notice('import completed', ['feed' => 'orders']);
    return $report;
}
