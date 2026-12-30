<?php
/**
 * Clientes y cartera (etapa 4, adaptado de v2). La cartera es un saldo en pesos que escribe una persona: no sale de los pedidos
 * ni los cambia, y no depende de que los pedidos reales estén encendidos. Las fichas se crean y editan con Orders::saveCustomer.
 */
class Customers
{
    public const WARN_DAYS = 20;
    public const LATE_DAYS = 40;
    public const FILTERS = ['debe', '20', '40'];

    /** Fecha de hoy en Colombia (el servidor puede estar en UTC). */
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('America/Bogota'));
    }

    /** Días debiendo; 0 = al día o sin fecha. */
    public static function days(array $c): int
    {
        if ((float) ($c['balance'] ?? 0) <= 0 || empty($c['debt_since'])) return 0;
        $since = new DateTimeImmutable((string) $c['debt_since'], new DateTimeZone('America/Bogota'));
        return max(0, (int) $since->diff(self::today())->format('%r%a'));
    }

    /** Condición SQL de «debe hace más de N días». */
    private static function older(int $days): array
    {
        return ['balance > 0 AND debt_since < ?', self::today()->modify("-$days days")->format('Y-m-d')];
    }

    /** {clients, owing, total, over20, over40} */
    public static function summary(PDO $db): array
    {
        [, $d20] = self::older(self::WARN_DAYS);
        [, $d40] = self::older(self::LATE_DAYS);
        $s = $db->prepare('SELECT COUNT(*) AS clients, COALESCE(SUM(balance > 0), 0) AS owing, COALESCE(SUM(GREATEST(balance, 0)), 0) AS total,
            COALESCE(SUM(balance > 0 AND debt_since < ?), 0) AS over20, COALESCE(SUM(balance > 0 AND debt_since < ?), 0) AS over40 FROM customers');
        $s->execute([$d20, $d40]);
        return array_map('intval', $s->fetch(PDO::FETCH_ASSOC));
    }

    /** Lista: los que deben van primero, del más antiguo al más nuevo; el resto por nombre. */
    public static function search(PDO $db, string $q, string $filter = '', int $limit = 200): array
    {
        $where = ['1 = 1'];
        $args = [];
        $q = mb_substr(trim($q), 0, 80);
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $digits = preg_replace('/\D+/', '', $q);
            $where[] = "(name LIKE ? OR city LIKE ? OR doc_id LIKE ? OR (? <> '' AND phone_key LIKE ?))";
            array_push($args, $like, $like, $like, $digits, '%' . $digits . '%');
        }
        if ($filter === 'debe') $where[] = 'balance > 0';
        if ($filter === '20' || $filter === '40') {
            [$sql, $cut] = self::older((int) $filter);
            $where[] = $sql;
            $args[] = $cut;
        }
        $s = $db->prepare('SELECT id, name, phone, city, balance, debt_since FROM customers WHERE ' . implode(' AND ', $where) .
            ' ORDER BY (balance > 0) DESC, debt_since IS NULL, debt_since, name, id LIMIT ' . max(1, $limit));
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function find(PDO $db, int $id): ?array
    {
        $s = $db->prepare('SELECT id, name, phone, doc_id, city, address, note, balance, debt_since, balance_note FROM customers WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Pesos enteros escritos a mano: «1,250,000», «1.250.000», «$1250000», «1,250,000.00». null = no es un número. */
    public static function pesos(string $raw): ?int
    {
        $raw = trim(preg_replace('/[.,]\d{1,2}\s*$/', '', trim($raw)));
        if ($raw === '') return 0;
        if (!preg_match('/^\$?\s*\d[\d., ]*$/', $raw)) return null; // un signo menos o letras no se adivinan
        $digits = preg_replace('/\D/', '', $raw);
        return strlen($digits) <= 11 ? (int) $digits : null;
    }

    /**
     * Guarda el saldo y deja el registro. $since = 'Y-m-d' escrito por la persona; vacío o futuro = se conserva el anterior,
     * o es hoy si empieza a deber. Con saldo 0 la fecha se borra.
     */
    public static function setBalance(PDO $db, int $id, int $balance, string $since, string $note, string $user): void
    {
        $note = mb_substr(trim($note), 0, 255);
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $since, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && $since <= self::today()->format('Y-m-d');
        $db->beginTransaction();
        try {
            $s = $db->prepare('SELECT balance, debt_since, balance_note FROM customers WHERE id = ? FOR UPDATE');
            $s->execute([$id]);
            $old = $s->fetch(PDO::FETCH_ASSOC);
            if (!$old) throw new InvalidArgumentException('Ese cliente no existe.');
            $date = $balance <= 0 ? null : ($valid ? $since : ($old['debt_since'] ?: self::today()->format('Y-m-d')));
            if ((int) round((float) $old['balance']) !== $balance || $old['debt_since'] !== $date || $old['balance_note'] !== $note) {
                $db->prepare('UPDATE customers SET balance = ?, debt_since = ?, balance_note = ? WHERE id = ?')->execute([$balance, $date, $note, $id]);
                $db->prepare('INSERT INTO customer_balance_log (customer_id, balance_before, balance_after, debt_since, note, user_name) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$id, $old['balance'], $balance, $date, $note, mb_substr($user, 0, 120)]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function log(PDO $db, int $id): array
    {
        $s = $db->prepare('SELECT balance_before, balance_after, debt_since, note, user_name, created_at FROM customer_balance_log WHERE customer_id = ? ORDER BY id DESC LIMIT 30');
        $s->execute([$id]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
}
