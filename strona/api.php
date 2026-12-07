<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/db.php';

function respond(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 400): never {
    respond(['error' => $message], $status);
}

function body(): array {
    $data = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($data)) fail('Nieprawidłowe dane JSON.');
    return $data;
}

function requirePost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('Wymagana metoda POST.', 405);
    }
}

function requireRole(array $roles): void {
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
        fail('Brak uprawnień.', 403);
    }
}

function positiveId(mixed $value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ]);
    if ($id === false) fail('Nieprawidłowy identyfikator.');
    return (int)$id;
}

function validDate(mixed $value): string {
    $date = (string)$value;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    if (!$d || $d->format('Y-m-d') !== $date) {
        fail('Nieprawidłowa data.');
    }
    if ($date < date('Y-m-d')) {
        fail('Nie można wybrać przeszłej daty.');
    }
    return $date;
}

function validTime(mixed $value): string {
    $time = substr((string)$value, 0, 5);
    $hours = [
        '09:00', '10:00', '11:00',
        '12:00', '13:00', '14:00',
        '15:00', '16:00', '17:00'
    ];

    if (!in_array($time, $hours, true)) {
        fail('Nieprawidłowa godzina.');
    }
    return $time;
}

function validPhone(mixed $value): string {
    $phone = preg_replace('/\D+/', '', (string)$value);

    if (strlen($phone) < 9 || strlen($phone) > 15) {
        fail('Nieprawidłowy numer telefonu.');
    }
    return $phone;
}

function validPrice(mixed $value): float {
    if (!is_numeric($value)) fail('Nieprawidłowa cena.');
    $price = (float)$value;

    if ($price < 1 || $price > 10000) {
        fail('Cena musi wynosić od 1 do 10000 zł.');
    }
    return round($price, 2);
}

function validDuration(mixed $value): int {
    $duration = filter_var($value, FILTER_VALIDATE_INT);

    if ($duration === false || $duration < 15 || $duration > 480) {
        fail('Nieprawidłowy czas usługi.');
    }
    return $duration;
}

function minutes(string $time): int {
    $parts = explode(':', $time);
    return (int)$parts[0] * 60 + (int)$parts[1];
}

function overlaps(
    string $a, int $durationA,
    string $b, int $durationB
): bool {
    return minutes($a) < minutes($b) + $durationB
        && minutes($b) < minutes($a) + $durationA;
}

function visitRows(PDO $pdo): array {
    $sql = "
        SELECT
            r.id,
            k.imie_nazwisko,
            k.telefon,
            u.nazwa AS usluga,
            CONCAT_WS(' ', p.imie, p.nazwisko) AS pracownik,
            r.pracownik_id,
            r.usluga_id,
            r.data_wizyty,
            r.godzina,
            r.cena_wizyty,
            r.status
        FROM rezerwacje r
        JOIN klienci k ON k.id = r.klient_id
        JOIN pracownicy p ON p.id = r.pracownik_id
        JOIN uslugi u ON u.id = r.usluga_id
        ORDER BY r.data_wizyty DESC, r.godzina DESC
    ";
    return $pdo->query($sql)->fetchAll();
}

function checkAvailability(
    PDO $pdo,
    int $employeeId,
    int $serviceId,
    string $date,
    string $time
): void {
    $stmt = $pdo->prepare("
        SELECT czas_trwania
        FROM uslugi
        WHERE id = ? AND aktywna = 1
    ");
    $stmt->execute([$serviceId]);
    $duration = $stmt->fetchColumn();

    if ($duration === false) fail('Nie znaleziono usługi.');
    $duration = (int)$duration;

    if (minutes($time) + $duration > 1080) {
        fail('Usługa nie zmieści się w godzinach pracy.');
    }

    if (strtotime("$date $time") <= time()) {
        fail('Wybierz przyszły termin.');
    }

    $stmt = $pdo->prepare("
        SELECT r.godzina, u.czas_trwania
        FROM rezerwacje r
        JOIN uslugi u ON u.id = r.usluga_id
        WHERE r.pracownik_id = ?
          AND r.data_wizyty = ?
          AND r.status = 'aktywna'
    ");
    $stmt->execute([$employeeId, $date]);

    foreach ($stmt->fetchAll() as $row) {
        if (overlaps(
            $time,
            $duration,
            substr($row['godzina'], 0, 5),
            (int)$row['czas_trwania']
        )) {
            fail('Ten termin jest już zajęty.', 409);
        }
    }

    $stmt = $pdo->prepare("
        SELECT godzina
        FROM zablokowane_terminy
        WHERE pracownik_id = ?
          AND data_blokady = ?
    ");
    $stmt->execute([$employeeId, $date]);

    foreach ($stmt->fetchAll() as $row) {
        if (overlaps(
            $time,
            $duration,
            substr($row['godzina'], 0, 5),
            60
        )) {
            fail('Ten termin jest zablokowany.', 409);
        }
    }
}

$action = $_GET['action'] ?? '';

try {

    // SPRAWDZANIE LOGOWANIA

    if ($action === 'session') {
        respond([
            'role' => $_SESSION['role'] ?? null
        ]);
    }

    // POBIERANIE USŁUG

    if ($action === 'services') {
        $stmt = $pdo->query("
            SELECT id, nazwa, opis, cena,
                   czas_trwania, zdjecie
            FROM uslugi
            WHERE aktywna = 1
            ORDER BY id
        ");

        respond(['services' => $stmt->fetchAll()]);
    }

    // POBIERANIE PRACOWNIKÓW

    if ($action === 'employees') {
        $stmt = $pdo->query("
            SELECT id, imie, nazwisko
            FROM pracownicy
            WHERE aktywny = 1
            ORDER BY id
        ");

        respond(['employees' => $stmt->fetchAll()]);
    }

    // ZABLOKOWANE TERMINY

    if ($action === 'blocked') {
        $stmt = $pdo->query("
            SELECT
                z.id,
                z.pracownik_id,
                z.data_blokady,
                z.godzina,
                CONCAT_WS(' ', p.imie, p.nazwisko) AS imie
            FROM zablokowane_terminy z
            JOIN pracownicy p ON p.id = z.pracownik_id
            WHERE z.data_blokady >= CURDATE()
            ORDER BY z.data_blokady, z.godzina
        ");

        respond(['blocked' => $stmt->fetchAll()]);
    }

    // WSZYSTKIE REZERWACJE

    if ($action === 'all_visits') {
        requireRole(['admin', 'pracownik']);

        respond(['visits' => visitRows($pdo)]);
    }

    // WIZYTY KLIENTA

    if ($action === 'my_visits') {
        $phone = validPhone($_GET['phone'] ?? '');

        $stmt = $pdo->prepare("
            SELECT
                r.id,
                k.imie_nazwisko,
                k.telefon,
                u.nazwa AS usluga,
                CONCAT_WS(' ', p.imie, p.nazwisko) AS pracownik,
                r.data_wizyty,
                r.godzina,
                r.cena_wizyty,
                r.status
            FROM rezerwacje r
            JOIN klienci k ON k.id = r.klient_id
            JOIN pracownicy p ON p.id = r.pracownik_id
            JOIN uslugi u ON u.id = r.usluga_id
            WHERE k.telefon = ?
            ORDER BY r.data_wizyty DESC, r.godzina DESC
        ");

        $stmt->execute([$phone]);

        respond(['visits' => $stmt->fetchAll()]);
    }

    requirePost();
    $data = body();

    // LOGOWANIE

    if ($action === 'login') {
        $login = trim((string)($data['login'] ?? ''));
        $password = (string)($data['password'] ?? '');

        $stmt = $pdo->prepare("
            SELECT id, login, haslo, rola
            FROM uzytkownicy
            WHERE login = ?
            LIMIT 1
        ");

        $stmt->execute([$login]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['haslo'])) {
            fail('Nieprawidłowy login lub hasło.', 401);
        }

        session_regenerate_id(true);

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['role'] = $user['rola'];

        respond([
            'ok' => true,
            'role' => $user['rola']
        ]);
    }

    // WYLOGOWANIE

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();

        respond(['ok' => true]);
    }

    // DODAWANIE REZERWACJI

    if ($action === 'book') {
        $employeeId = positiveId($data['employee_id'] ?? null);
        $serviceId = positiveId($data['service_id'] ?? null);
        $date = validDate($data['date'] ?? '');
        $time = validTime($data['time'] ?? '');

        $name = trim((string)($data['name'] ?? ''));
        $phone = validPhone($data['phone'] ?? '');

        if (mb_strlen($name) < 3) {
            fail('Podaj imię i nazwisko.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id
            FROM pracownicy
            WHERE id = ? AND aktywny = 1
            FOR UPDATE
        ");

        $stmt->execute([$employeeId]);

        if (!$stmt->fetch()) {
            fail('Nie znaleziono pracownika.');
        }

        checkAvailability(
            $pdo,
            $employeeId,
            $serviceId,
            $date,
            $time
        );

        $stmt = $pdo->prepare("
            SELECT id
            FROM klienci
            WHERE telefon = ?
            LIMIT 1
        ");

        $stmt->execute([$phone]);
        $clientId = $stmt->fetchColumn();

        if (!$clientId) {
            $stmt = $pdo->prepare("
                INSERT INTO klienci (imie_nazwisko, telefon)
                VALUES (?, ?)
            ");

            $stmt->execute([$name, $phone]);
            $clientId = $pdo->lastInsertId();
        } else {
            $stmt = $pdo->prepare("
                UPDATE klienci
                SET imie_nazwisko = ?
                WHERE id = ?
            ");

            $stmt->execute([$name, $clientId]);
        }

        $stmt = $pdo->prepare("
            SELECT cena
            FROM uslugi
            WHERE id = ? AND aktywna = 1
        ");

        $stmt->execute([$serviceId]);
        $price = $stmt->fetchColumn();

        if ($price === false) {
            fail('Nie znaleziono usługi.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO rezerwacje (
                klient_id,
                pracownik_id,
                usluga_id,
                data_wizyty,
                godzina,
                cena_wizyty,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, 'aktywna')
        ");

        $stmt->execute([
            $clientId,
            $employeeId,
            $serviceId,
            $date,
            $time,
            $price
        ]);

        $id = (int)$pdo->lastInsertId();

        $pdo->commit();

        respond(['ok' => true, 'id' => $id]);
    }

    // ANULOWANIE REZERWACJI

    if ($action === 'cancel') {
        $id = positiveId($data['id'] ?? null);

        if (!in_array(
            $_SESSION['role'] ?? '',
            ['admin', 'pracownik'],
            true
        )) {
            $phone = validPhone($data['phone'] ?? '');

            $stmt = $pdo->prepare("
                SELECT r.id
                FROM rezerwacje r
                JOIN klienci k ON k.id = r.klient_id
                WHERE r.id = ? AND k.telefon = ?
            ");

            $stmt->execute([$id, $phone]);

            if (!$stmt->fetch()) {
                fail('Nie można anulować wizyty.', 403);
            }
        }

        $stmt = $pdo->prepare("
            UPDATE rezerwacje
            SET status = 'anulowana'
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        respond(['ok' => true]);
    }

    // DODAWANIE PRACOWNIKA

    if ($action === 'add_employee') {
        requireRole(['admin']);

        $name = trim((string)($data['name'] ?? ''));

        if (mb_strlen($name) < 2) {
            fail('Podaj imię pracownika.');
        }

        $parts = preg_split('/\s+/', $name, 2);
        $firstName = $parts[0];
        $lastName = $parts[1] ?? '';

        $stmt = $pdo->prepare("
            INSERT INTO pracownicy (imie, nazwisko, aktywny)
            VALUES (?, ?, 1)
        ");

        $stmt->execute([$firstName, $lastName]);

        respond([
            'ok' => true,
            'id' => (int)$pdo->lastInsertId()
        ]);
    }

    // USUWANIE PRACOWNIKA

    if ($action === 'remove_employee') {
        requireRole(['admin']);

        $id = positiveId($data['id'] ?? null);

        $stmt = $pdo->prepare("
            UPDATE pracownicy
            SET aktywny = 0
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        respond(['ok' => true]);
    }

    // DODAWANIE USŁUGI

    if ($action === 'add_service') {
        requireRole(['admin']);

        $name = trim((string)($data['name'] ?? ''));
        $description = trim(
            (string)($data['description'] ?? '')
        );

        $price = validPrice($data['price'] ?? null);
        $duration = validDuration($data['duration'] ?? null);

        if (mb_strlen($name) < 2) {
            fail('Podaj nazwę usługi.');
        }

        $image = 'https://images.unsplash.com/photo-1562322140-8baeececf3df?auto=format&fit=crop&w=750&q=85';

        $stmt = $pdo->prepare("
            INSERT INTO uslugi (
                nazwa, opis, cena,
                czas_trwania, zdjecie, aktywna
            )
            VALUES (?, ?, ?, ?, ?, 1)
        ");

        $stmt->execute([
            $name,
            $description,
            $price,
            $duration,
            $image
        ]);

        respond([
            'ok' => true,
            'id' => (int)$pdo->lastInsertId()
        ]);
    }

    // ZMIANA CENY USŁUGI

    if ($action === 'update_price') {
        requireRole(['admin']);

        $id = positiveId($data['id'] ?? null);
        $price = validPrice($data['price'] ?? null);

        $stmt = $pdo->prepare("
            UPDATE uslugi
            SET cena = ?
            WHERE id = ?
        ");

        $stmt->execute([$price, $id]);

        respond(['ok' => true]);
    }

    // USUWANIE USŁUGI

    if ($action === 'remove_service') {
        requireRole(['admin']);

        $id = positiveId($data['id'] ?? null);

        $stmt = $pdo->prepare("
            UPDATE uslugi
            SET aktywna = 0
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        respond(['ok' => true]);
    }

    // BLOKOWANIE TERMINU

    if ($action === 'block') {
        requireRole(['admin', 'pracownik']);

        $employeeId = positiveId($data['employee_id'] ?? null);
        $date = validDate($data['date'] ?? '');
        $time = validTime($data['time'] ?? '');

        $stmt = $pdo->prepare("
            INSERT INTO zablokowane_terminy (
                pracownik_id,
                data_blokady,
                godzina
            )
            VALUES (?, ?, ?)
        ");

        $stmt->execute([$employeeId, $date, $time]);

        respond(['ok' => true]);
    }

    // ODBLOKOWANIE TERMINU

    if ($action === 'unblock') {
        requireRole(['admin', 'pracownik']);

        $id = positiveId($data['id'] ?? null);

        $stmt = $pdo->prepare("
            DELETE FROM zablokowane_terminy
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        respond(['ok' => true]);
    }

    fail('Nieznana akcja.', 404);

} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());
    fail('Błąd bazy danych.', 500);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());
    fail('Błąd serwera.', 500);
}
