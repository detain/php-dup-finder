<?php
namespace Fixtures\DbAware;

/**
 * E-83 db-aware golden corpus: two raw SELECTs identical in verb and
 * column set, differing ONLY in the table name. With --db-aware off the
 * aggressive literal blanking erases the SQL strings and the pair welds
 * into a fabricated EXACT bucket; the DbOpCanonicalizer instead rewrites
 * each bare $this->db->query(...) into __DB_READ__(__DB_T_<table>,
 * __DB_V_SELECT, __DB_COLS_<set>) so the table token survives blanking
 * and the pair can only merge as a near-duplicate (engine-002
 * discrimination, once-193).
 */
class LedgerDao
{
    private $db;

    public function ledgerSummary($accountId)
    {
        // E-83 span pad - comments never enter the canonical AST
        $rows = $this->db->query('SELECT id, amount, note FROM ledger WHERE amount > 100');
        $total = 0.0;
        foreach ($rows as $row) {
            $total += $row['amount'];
        }
        return ['rows' => $rows, 'total' => $total];
    }

    public function archiveSummary($accountId)
    {
        // E-83 span pad - comments never enter the canonical AST
        $rows = $this->db->query('SELECT id, amount, note FROM archive WHERE amount > 100');
        $total = 0.0;
        foreach ($rows as $row) {
            $total += $row['amount'];
        }
        return ['rows' => $rows, 'total' => $total];
    }
}
