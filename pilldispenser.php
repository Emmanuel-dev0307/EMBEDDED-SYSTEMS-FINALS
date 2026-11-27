<?php
session_start();

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

$apiName = $_GET['api'] ?? '';
$isApiRequest = in_array($apiName, ['presets', 'history', 'chambers'], true);
if (!isset($_SESSION['user_id'])) {
    if ($isApiRequest) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Please sign in again.']);
    } else {
        header('Location: index.php');
    }
    exit;
}

if (!$isApiRequest && ($_SESSION['role'] ?? 'user') === 'admin') {
    header('Location: admin.php');
    exit;
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if ($isApiRequest) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    mysqli_report(MYSQLI_REPORT_OFF);
    $connection = @new mysqli('localhost', 'root', '', 'pilldispenser');
    if ($connection->connect_errno) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not connect to the database.']);
        exit;
    }
    $connection->set_charset('utf8mb4');
    $userId = (int) $_SESSION['user_id'];

    if ($apiName === 'chambers' && !$connection->query(
        'CREATE TABLE IF NOT EXISTS chamber_contents (
            user_id INT NOT NULL,
            chamber_name VARCHAR(20) NOT NULL,
            contents VARCHAR(255) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, chamber_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    )) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not prepare chamber storage.']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $apiName === 'chambers') {
        $statement = $connection->prepare(
            'SELECT chamber_name, contents FROM chamber_contents WHERE user_id = ?'
        );
        if (!$statement) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not read chamber contents.']);
            exit;
        }
        $statement->bind_param('i', $userId);
        if (!$statement->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not read chamber contents.']);
            exit;
        }
        $result = $statement->get_result();
        $contents = [];
        while ($row = $result->fetch_assoc()) {
            $contents[$row['chamber_name']] = $row['contents'];
        }
        echo json_encode(['contents' => $contents]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $apiName === 'presets') {
        $statement = $connection->prepare(
            "SELECT id, preset_name, TIME_FORMAT(preset_time, '%H:%i') AS preset_time, days, chambers, auto_repeat
             FROM presets WHERE user_id = ? ORDER BY id DESC"
        );
        if (!$statement) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not read presets. Check that the presets table exists.']);
            exit;
        }
        $statement->bind_param('i', $userId);
        $statement->execute();
        $result = $statement->get_result();
        $presets = [];
        while ($row = $result->fetch_assoc()) {
            $presets[] = [
                'id' => (int) $row['id'],
                'name' => $row['preset_name'],
                'time' => $row['preset_time'] ?? '',
                'days' => json_decode($row['days'], true) ?: [],
                'pills' => json_decode($row['chambers'], true) ?: [],
                'autoRepeat' => (bool) $row['auto_repeat'],
            ];
        }
        echo json_encode(['presets' => $presets]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $apiName === 'history') {
        $statement = $connection->prepare(
            "SELECT id, preset_name, DATE_FORMAT(created_at, '%b %e, %Y, %h:%i:%s %p') AS timestamp,
                    chambers, trigger_type
             FROM dispense_history WHERE user_id = ? ORDER BY id DESC LIMIT 50"
        );
        if (!$statement) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not read history. Check that the dispense_history table exists.']);
            exit;
        }
        $statement->bind_param('i', $userId);
        $statement->execute();
        $result = $statement->get_result();
        $history = [];
        while ($row = $result->fetch_assoc()) {
            $chamberData = json_decode($row['chambers'], true) ?: [];
            $pills = isset($chamberData['pills']) && is_array($chamberData['pills'])
                ? $chamberData['pills']
                : $chamberData;
            $contents = isset($chamberData['contents']) && is_array($chamberData['contents'])
                ? $chamberData['contents']
                : [];
            $history[] = [
                'id' => (int) $row['id'],
                'name' => $row['preset_name'],
                'timestamp' => $row['timestamp'],
                'pills' => $pills,
                'contents' => $contents,
                'type' => $row['trigger_type'],
            ];
        }
        echo json_encode(['history' => $history]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed.']);
        exit;
    }

    $requestToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($csrfToken, $requestToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'Request verification failed. Refresh the page and try again.']);
        exit;
    }

    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request data.']);
        exit;
    }

    $action = $payload['action'] ?? '';
    $presetId = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT);

    if ($apiName === 'chambers') {
        $allowedPills = ['Chamber 1', 'Chamber 2', 'Chamber 3', 'Chamber 4', 'Chamber 5', 'Chamber 6', 'Chamber 7'];
        $chamber = $payload['chamber'] ?? '';
        $rawContents = $payload['contents'] ?? null;
        $contents = is_string($rawContents) ? trim($rawContents) : '';
        if ($action !== 'save' || !is_string($chamber) || !in_array($chamber, $allowedPills, true) ||
            $contents === '' || strlen($contents) > 255) {
            http_response_code(400);
            echo json_encode(['error' => 'Enter contents for a valid chamber (up to 255 characters).']);
            exit;
        }

        if (!$connection->begin_transaction()) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not begin saving chamber contents.']);
            exit;
        }
        $statement = $connection->prepare(
            'INSERT INTO chamber_contents (user_id, chamber_name, contents) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE contents = VALUES(contents)'
        );
        if (!$statement) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not save chamber contents.']);
            exit;
        }
        $statement->bind_param('iss', $userId, $chamber, $contents);
        if (!$statement->execute()) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not save chamber contents.']);
            exit;
        }

        $pillsJson = json_encode(['pills' => [$chamber], 'contents' => [$chamber => $contents]]);
        $historyName = $chamber . ' contents saved';
        $triggerType = 'Manual';
        $historyStatement = $connection->prepare(
            'INSERT INTO dispense_history (user_id, preset_name, chambers, trigger_type) VALUES (?, ?, ?, ?)'
        );
        if (!$historyStatement) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not record chamber contents in history.']);
            exit;
        }
        $historyStatement->bind_param('isss', $userId, $historyName, $pillsJson, $triggerType);
        if (!$historyStatement->execute()) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not record chamber contents in history.']);
            exit;
        }

        $historyId = (int) $connection->insert_id;
        $trimStatement = $connection->prepare(
            'DELETE FROM dispense_history WHERE user_id = ? AND id NOT IN
             (SELECT id FROM (SELECT id FROM dispense_history WHERE user_id = ? ORDER BY id DESC LIMIT 50) AS recent_history)'
        );
        if (!$trimStatement || !$trimStatement->bind_param('ii', $userId, $userId) || !$trimStatement->execute()) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not finish recording chamber contents in history.']);
            exit;
        }
        $timeStatement = $connection->prepare(
            "SELECT DATE_FORMAT(created_at, '%b %e, %Y, %h:%i:%s %p') AS timestamp
             FROM dispense_history WHERE id = ? AND user_id = ?"
        );
        if (!$timeStatement || !$timeStatement->bind_param('ii', $historyId, $userId) || !$timeStatement->execute()) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not read the chamber history timestamp.']);
            exit;
        }
        $timeResult = $timeStatement->get_result()->fetch_assoc();
        if (!$connection->commit()) {
            $connection->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Could not finish saving chamber contents.']);
            exit;
        }

        echo json_encode([
            'contents' => [$chamber => $contents],
            'record' => [
                'id' => $historyId,
                'name' => $historyName,
                'timestamp' => $timeResult['timestamp'] ?? '',
                'pills' => [$chamber],
                'contents' => [$chamber => $contents],
                'type' => $triggerType,
            ],
        ]);
        exit;
    }

    if ($apiName === 'history') {
        if ($action === 'clear') {
            $statement = $connection->prepare('DELETE FROM dispense_history WHERE user_id = ?');
            if (!$statement) {
                http_response_code(500);
                echo json_encode(['error' => 'Could not clear history.']);
                exit;
            }
            $statement->bind_param('i', $userId);
            if (!$statement->execute()) {
                http_response_code(500);
                echo json_encode(['error' => 'Could not clear history.']);
                exit;
            }
            echo json_encode(['success' => true]);
            exit;
        }

        if ($action !== 'create') {
            http_response_code(400);
            echo json_encode(['error' => 'Unknown history action.']);
            exit;
        }

        $name = trim((string) ($payload['name'] ?? ''));
        $pills = $payload['pills'] ?? [];
        $contents = $payload['contents'] ?? [];
        $triggerType = $payload['type'] ?? '';
        $allowedPills = ['Chamber 1', 'Chamber 2', 'Chamber 3', 'Chamber 4', 'Chamber 5', 'Chamber 6', 'Chamber 7'];
        $invalidPills = is_array($pills) ? array_filter($pills, function ($pill) use ($allowedPills) {
            return !is_string($pill) || !in_array($pill, $allowedPills, true);
        }) : ['invalid'];
        $invalidContents = !is_array($contents) || !is_array($pills);
        if (is_array($contents) && is_array($pills)) {
            foreach ($contents as $chamberName => $chamberContents) {
                if (!is_string($chamberName) || !in_array($chamberName, $allowedPills, true) ||
                    !is_string($chamberContents) || strlen($chamberContents) > 255 ||
                    !in_array($chamberName, $pills, true)) {
                    $invalidContents = true;
                    break;
                }
            }
        }
        if ($name === '' || strlen($name) > 100 || !$pills || $invalidPills || $invalidContents ||
            !in_array($triggerType, ['Manual', 'Auto-Schedule'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid history entry.']);
            exit;
        }

        $pills = array_values(array_unique($pills));
        $pillsJson = json_encode(['pills' => $pills, 'contents' => $contents]);
        $statement = $connection->prepare(
            'INSERT INTO dispense_history (user_id, preset_name, chambers, trigger_type) VALUES (?, ?, ?, ?)'
        );
        if (!$statement) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not save history. Check the dispense_history table schema.']);
            exit;
        }
        $statement->bind_param('isss', $userId, $name, $pillsJson, $triggerType);
        if (!$statement->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not save history.']);
            exit;
        }
        $historyId = (int) $connection->insert_id;

        $trimStatement = $connection->prepare(
            'DELETE FROM dispense_history WHERE user_id = ? AND id NOT IN
             (SELECT id FROM (SELECT id FROM dispense_history WHERE user_id = ? ORDER BY id DESC LIMIT 50) AS recent_history)'
        );
        if ($trimStatement) {
            $trimStatement->bind_param('ii', $userId, $userId);
            $trimStatement->execute();
        }
        $timeStatement = $connection->prepare("SELECT DATE_FORMAT(created_at, '%b %e, %Y, %h:%i:%s %p') AS timestamp FROM dispense_history WHERE id = ? AND user_id = ?");
        $timeStatement->bind_param('ii', $historyId, $userId);
        $timeStatement->execute();
        $timeResult = $timeStatement->get_result()->fetch_assoc();
        echo json_encode(['record' => [
            'id' => $historyId,
            'name' => $name,
            'timestamp' => $timeResult['timestamp'] ?? '',
            'pills' => $pills,
            'contents' => $contents,
            'type' => $triggerType,
        ]]);
        exit;
    }

    if ($action === 'create') {
        $name = trim((string) ($payload['name'] ?? ''));
        $time = (string) ($payload['time'] ?? '');
        $days = $payload['days'] ?? [];
        $pills = $payload['pills'] ?? [];
        $allowedDays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $allowedPills = ['Chamber 1', 'Chamber 2', 'Chamber 3', 'Chamber 4', 'Chamber 5', 'Chamber 6', 'Chamber 7'];

        if ($name === '' || strlen($name) > 100 || !is_array($days) || !is_array($pills)) {
            http_response_code(400);
            echo json_encode(['error' => 'Enter a preset name and select valid days and chambers.']);
            exit;
        }
        if ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            http_response_code(400);
            echo json_encode(['error' => 'Enter a valid preset time.']);
            exit;
        }
        $invalidDays = array_filter($days, function ($day) use ($allowedDays) {
            return !is_string($day) || !in_array($day, $allowedDays, true);
        });
        $invalidPills = array_filter($pills, function ($pill) use ($allowedPills) {
            return !is_string($pill) || !in_array($pill, $allowedPills, true);
        });
        if ($invalidDays || !$pills || $invalidPills) {
            http_response_code(400);
            echo json_encode(['error' => 'Select at least one valid chamber and only valid days.']);
            exit;
        }

        $days = array_values(array_unique($days));
        $pills = array_values(array_unique($pills));
        $daysJson = json_encode($days);
        $pillsJson = json_encode($pills);
        $timeValue = $time === '' ? null : $time;
        $statement = $connection->prepare(
            'INSERT INTO presets (user_id, preset_name, preset_time, days, chambers, auto_repeat)
             VALUES (?, ?, ?, ?, ?, 1)'
        );
        if (!$statement) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not save the preset. Check the presets table schema.']);
            exit;
        }
        $statement->bind_param('issss', $userId, $name, $timeValue, $daysJson, $pillsJson);
        if (!$statement->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Could not save the preset.']);
            exit;
        }
        echo json_encode(['preset' => [
            'id' => (int) $connection->insert_id,
            'name' => $name,
            'time' => $time,
            'days' => $days,
            'pills' => $pills,
            'autoRepeat' => true,
        ]]);
        exit;
    }

    if (!$presetId || $presetId < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid preset ID.']);
        exit;
    }

    if ($action === 'delete') {
        $statement = $connection->prepare('DELETE FROM presets WHERE id = ? AND user_id = ?');
        if ($statement) {
            $statement->bind_param('ii', $presetId, $userId);
        }
    } elseif ($action === 'update_auto') {
        $autoRepeat = !empty($payload['autoRepeat']) ? 1 : 0;
        $statement = $connection->prepare('UPDATE presets SET auto_repeat = ? WHERE id = ? AND user_id = ?');
        if ($statement) {
            $statement->bind_param('iii', $autoRepeat, $presetId, $userId);
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown preset action.']);
        exit;
    }

    if (!$statement || !$statement->execute()) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not update the preset.']);
        exit;
    }
    echo json_encode(['success' => true]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AUTO PILL DISPENSER</title>
    <link rel="stylesheet" href="pilldispenser.css">
</head>
<body>
    <div class="container">
        <!-- Top row with Title and Sign Out Button -->
        <div style="display: flex; justify-content: space-between; align-items: center; width: 100%; margin-bottom: 5px;">
            <div style="flex-grow: 1; text-align: center;">
                <h1>AUTO PILL DISPENSER</h1>
            </div>
            <button id="signOutBtn" class="btn" style="background-color: #e74c3c; color: white; padding: 6px 12px; font-size: 0.8rem; border-radius: 4px; border: none; cursor: pointer; white-space: nowrap;">Sign Out</button>
        </div>
        
        <p>Distributed Client–Server Embedded System</p>

        <div class="live-clock" id="liveClock">Loading time...</div>

        <!-- 7 Chambers Selection -->
        <div class="btn-group">
            <button class="btn pill-btn" data-pill="Chamber 1">Chamber 1</button>
            <button class="btn pill-btn" data-pill="Chamber 2">Chamber 2</button>
            <button class="btn pill-btn" data-pill="Chamber 3">Chamber 3</button>
            <button class="btn pill-btn" data-pill="Chamber 4">Chamber 4</button>
            <button class="btn pill-btn" data-pill="Chamber 5">Chamber 5</button>
            <button class="btn pill-btn" data-pill="Chamber 6">Chamber 6</button>
            <button class="btn pill-btn" data-pill="Chamber 7">Chamber 7</button>
        </div>

        <!-- Scrollable Active Selected Presets Area (Capacity for 7+ Presets with Auto Toggle) -->
        <div class="selected-preset-display" id="presetDisplayBox">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 8px;">
                <strong>Active / Saved Presets (Auto-Repeat Controls):</strong>
                <span style="font-size: 0.8rem; color: #7f8c8d;">Scroll to view more</span>
            </div>
            <!-- Scrollable container wrapper -->
            <div id="activePresetsContainer" style="max-height: 180px; overflow-y: auto; display: flex; flex-direction: column; gap: 6px; padding-right: 4px;">
                <p id="selectedPresetText" style="color: #7f8c8d; font-style: italic; margin: 5px 0;">None (Manual Selection active)</p>
            </div>
        </div>

        <div class="preset-input-box">
            <div class="preset-controls-row">
                <input type="text" id="presetNameInput" placeholder="Preset Name (e.g. Morning)">
                <input type="time" id="presetTimeInput" class="time-input">
            </div>
            
            <!-- Days of the week & Daily option selection -->
            <div class="days-selector-group">
                <div class="daily-toggle-row">
                    <label class="day-label" style="flex-direction: row; gap: 6px;">
                        <input type="checkbox" id="dailyCheckbox"> <b>Daily (Every day)</b>
                    </label>
                </div>
                <div class="days-row">
                    <label class="day-label">Sun <input type="checkbox" name="presetDay" value="Sun"></label>
                    <label class="day-label">Mon <input type="checkbox" name="presetDay" value="Mon"></label>
                    <label class="day-label">Tue <input type="checkbox" name="presetDay" value="Tue"></label>
                    <label class="day-label">Wed <input type="checkbox" name="presetDay" value="Wed"></label>
                    <label class="day-label">Thu <input type="checkbox" name="presetDay" value="Thu"></label>
                    <label class="day-label">Fri <input type="checkbox" name="presetDay" value="Fri"></label>
                    <label class="day-label">Sat <input type="checkbox" name="presetDay" value="Sat"></label>
                </div>
            </div>

            <button class="btn btn-save" id="savePresetBtn">Save Preset</button>
        </div>

        <div class="action-group">
            <button class="btn btn-find" id="findPresetBtn">Select Preset</button>
            <button class="btn btn-run-main" id="runSelectedBtn">Run Selected Chambers</button>
        </div>
        
        <!-- History Action Button -->
        <div style="margin-top: 10px;">
            <button class="btn" id="viewHistoryBtn" style="background-color: #34495e; color: white; width: 100%;">View Dispense History</button>
        </div>

        <div class="status-msg" id="statusMsg"></div>

        <div class="instructions-box">
            <ol style="padding-left: 15px; margin: 0;">
                <li>Click a chamber, enter its contents, and save it to highlight the chamber for selection.</li>
                <li>Enter a Name, pick a Time, and check <b>Daily</b> or specific Days.</li>
                <li>Click "Save Preset" to add it to your scrollable dashboard list where you can turn Auto-Repeat ON/OFF anytime.</li>
            </ol>
        </div>
    </div>

    <!-- Chamber Contents Modal -->
    <div class="modal-overlay" id="chamberModal">
        <div class="modal-content" style="text-align: left; max-width: 420px;">
            <h3 id="chamberModalTitle">Chamber Contents</h3>
            <label for="chamberContentsInput" style="display: block; margin-bottom: 6px;">What is in this chamber?</label>
            <textarea id="chamberContentsInput" rows="4" maxlength="255" autocomplete="off" spellcheck="true" aria-describedby="savedChamberContents" placeholder="For example, Biogesic 500 mg"></textarea>
            <p id="savedChamberContents" style="margin: 8px 0 16px; color: #7f8c8d; font-size: 0.9rem;"></p>
            <div style="display: flex; gap: 10px;">
                <button class="btn" id="saveChamberContentsBtn" style="flex: 1;">Confirm</button>
                <button class="btn btn-close" id="cancelChamberContentsBtn" style="flex: 1; margin-top: 0;">Cancel</button>
            </div>
        </div>
    </div>

    <!-- Saved Schedules & Presets Modal -->
    <div class="modal-overlay" id="presetModal">
        <div class="modal-content">
            <h3>Saved Schedules & Presets</h3>
            <div class="preset-list" id="modalPresetList">Fetching presets...</div>
            <button class="btn btn-close" id="closeModalBtn">Close</button>
        </div>
    </div>

    <!-- Dispense History Modal -->
    <div class="modal-overlay" id="historyModal" style="display: none;">
        <div class="modal-content" style="max-width: 500px;">
            <h3>Dispense History Logs</h3>
            <div class="preset-list" id="modalHistoryList" style="max-height: 250px; overflow-y: auto;">Fetching history...</div>
            <div style="display: flex; gap: 10px; margin-top: 15px;">
                <button class="btn" id="clearHistoryBtn" style="background-color: #e74c3c; color: white; flex: 1;">Clear History</button>
                <button class="btn btn-close" id="closeHistoryBtn" style="flex: 1; margin-top: 0;">Close</button>
            </div>
        </div>
    </div>

    <!-- Custom Auto-Repeat Confirmation Box Modal -->
    <div class="modal-overlay" id="autoPromptModal" style="display: none; z-index: 1001;">
        <div class="modal-content" style="text-align: center; max-width: 420px;">
            <h3 style="margin-bottom: 10px;">Auto-Repeat Setting</h3>
            <p id="autoPromptText" style="color: #555; margin-bottom: 20px; font-size: 0.95rem; line-height: 1.4;"></p>
            <div style="display: flex; flex-direction: column; gap: 8px;">
                <button class="btn" id="autoPromptYes" style="background-color: #27ae60; color: white; width: 100%;">Yes, Auto-Repeat</button>
                <button class="btn" id="autoPromptStop" style="background-color: #e74c3c; color: white; width: 100%;">Stop Auto-Repeat</button>
                <button class="btn" id="autoPromptNo" style="background-color: #95a5a6; color: white; width: 100%;">Cancel / Leave As Is</button>
            </div>
        </div>
    </div>

    <!-- Custom Clear History Confirmation Popup Modal -->
    <div class="modal-overlay" id="clearConfirmModal" style="display: none; z-index: 1002;">
        <div class="modal-content" style="text-align: center; max-width: 380px;">
            <h3 style="margin-bottom: 10px; color: #c0392b;">Clear History</h3>
            <p style="color: #555; margin-bottom: 20px; font-size: 0.95rem; line-height: 1.4;">Are you sure you want to clear all dispense history logs?</p>
            <div style="display: flex; gap: 10px;">
                <button class="btn" id="confirmClearYes" style="background-color: #e74c3c; color: white; flex: 1;">Yes, Clear</button>
                <button class="btn" id="confirmClearNo" style="background-color: #95a5a6; color: white; flex: 1; margin-top: 0;">Cancel</button>
            </div>
        </div>
    </div>

    <!-- Custom Delete Preset Confirmation Popup Modal (Used in Select Preset Modal) -->
    <div class="modal-overlay" id="deletePresetConfirmModal" style="display: none; z-index: 1003;">
        <div class="modal-content" style="text-align: center; max-width: 380px;">
            <h3 style="margin-bottom: 10px; color: #c0392b;">Delete Preset</h3>
            <p id="deletePresetConfirmText" style="color: #555; margin-bottom: 20px; font-size: 0.95rem; line-height: 1.4;">Are you sure you want to delete this preset?</p>
            <div style="display: flex; gap: 10px;">
                <button class="btn" id="confirmDeletePresetYes" style="background-color: #e74c3c; color: white; flex: 1;">Yes, Delete</button>
                <button class="btn" id="confirmDeletePresetNo" style="background-color: #95a5a6; color: white; flex: 1; margin-top: 0;">Cancel</button>
            </div>
        </div>
    </div>

    <script>
        // Handle Sign Out Button
        document.getElementById('signOutBtn').addEventListener('click', () => {
            localStorage.removeItem('isLoggedIn');
            window.location.href = 'pilldispenser.php?logout=1';
        });

        const csrfToken = <?php echo json_encode($csrfToken); ?>;
        let savedPresets = [];
        let presetsLoaded = false;

        async function apiRequest(apiName, method, payload) {
            const options = { method, credentials: 'same-origin' };
            if (payload) {
                options.headers = {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                };
                options.body = JSON.stringify(payload);
            }
            const response = await fetch(`pilldispenser.php?api=${apiName}`, options);
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.error || 'Preset request failed.');
            }
            return result;
        }

        function presetRequest(method, payload) {
            return apiRequest('presets', method, payload);
        }

        function historyRequest(method, payload) {
            return apiRequest('history', method, payload);
        }

        function chamberRequest(method, payload) {
            return apiRequest('chambers', method, payload);
        }

        async function loadPresets() {
            const result = await presetRequest('GET');
            savedPresets = result.presets;
            presetsLoaded = true;
        }

        let chamberContents = {};

        async function loadChamberContents() {
            const result = await chamberRequest('GET');
            chamberContents = result.contents;
        }

        // Track presets hidden from the dashboard without deleting them
        let hiddenDashboardPresets = JSON.parse(localStorage.getItem('hiddenDashboardPresets')) || {};
        
        let dispenseHistory = [];

        // Live Clock Functionality & Auto-Runner Schedule Checker
        function updateClock() {
            const clockElement = document.getElementById('liveClock');
            const now = new Date();
            
            const options = { 
                weekday: 'short', 
                year: 'numeric', 
                month: 'short', 
                day: 'numeric',
                hour: '2-digit', 
                minute: '2-digit', 
                second: '2-digit' 
            };
            clockElement.textContent = now.toLocaleDateString('en-US', options);

            // Check if day and time match any saved active schedules
            checkSchedules(now);
        }

        let lastTriggeredMinute = "";
        function checkSchedules(now) {
            if (!presetsLoaded) return;
            const daysMap = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const currentDay = daysMap[now.getDay()]; // e.g., "Mon"
            
            const hours = String(now.getHours()).padStart(2, '0');
            const minutes = String(now.getMinutes()).padStart(2, '0');
            const currentTimeStr = `${hours}:${minutes}`;

            // Create a unique tracking key for the exact minute + day combination
            const triggerKey = `${currentDay}-${currentTimeStr}`;
            if (triggerKey === lastTriggeredMinute) return;

            const presets = getPresets();
            
            // Find preset that matches time, includes today, AND has auto-repeat explicitly enabled by the user
            const matched = presets.find(p => 
                p.time === currentTimeStr && 
                p.days && 
                p.days.includes(currentDay) && 
                p.autoRepeat === true
            );

            if (matched) {
                lastTriggeredMinute = triggerKey;
                setActivePreset(matched);
                
                // Automatically run the dispenser on its own when due
                executeDispenserRun(matched.name, matched.pills, 'Auto-Schedule');
            }
        }

        setInterval(updateClock, 1000);
        updateClock(); // Initial call

        const pillButtons = document.querySelectorAll('.pill-btn');
        const saveBtn = document.getElementById('savePresetBtn');
        const findBtn = document.getElementById('findPresetBtn');
        const runSelectedBtn = document.getElementById('runSelectedBtn');
        const presetNameInput = document.getElementById('presetNameInput');
        const presetTimeInput = document.getElementById('presetTimeInput');
        const dailyCheckbox = document.getElementById('dailyCheckbox');
        const dayCheckboxes = document.querySelectorAll('input[name="presetDay"]');
        const statusMsg = document.getElementById('statusMsg');
        const activePresetsContainer = document.getElementById('activePresetsContainer');
        const chamberModal = document.getElementById('chamberModal');
        const chamberModalTitle = document.getElementById('chamberModalTitle');
        const chamberContentsInput = document.getElementById('chamberContentsInput');
        const savedChamberContents = document.getElementById('savedChamberContents');
        const saveChamberContentsBtn = document.getElementById('saveChamberContentsBtn');
        const cancelChamberContentsBtn = document.getElementById('cancelChamberContentsBtn');
        
        // Modal elements
        const modal = document.getElementById('presetModal');
        const modalPresetList = document.getElementById('modalPresetList');
        const closeModalBtn = document.getElementById('closeModalBtn');

        const historyModal = document.getElementById('historyModal');
        const viewHistoryBtn = document.getElementById('viewHistoryBtn');
        const modalHistoryList = document.getElementById('modalHistoryList');
        const clearHistoryBtn = document.getElementById('clearHistoryBtn');
        const closeHistoryBtn = document.getElementById('closeHistoryBtn');

        // Custom prompt elements
        const autoPromptModal = document.getElementById('autoPromptModal');
        const autoPromptText = document.getElementById('autoPromptText');
        const autoPromptYes = document.getElementById('autoPromptYes');
        const autoPromptStop = document.getElementById('autoPromptStop');
        const autoPromptNo = document.getElementById('autoPromptNo');

        // Custom clear confirmation modal elements
        const clearConfirmModal = document.getElementById('clearConfirmModal');
        const confirmClearYes = document.getElementById('confirmClearYes');
        const confirmClearNo = document.getElementById('confirmClearNo');

        // Custom delete preset confirmation modal elements
        const deletePresetConfirmModal = document.getElementById('deletePresetConfirmModal');
        const deletePresetConfirmText = document.getElementById('deletePresetConfirmText');
        const confirmDeletePresetYes = document.getElementById('confirmDeletePresetYes');
        const confirmDeletePresetNo = document.getElementById('confirmDeletePresetNo');

        let activePreset = null;
        let pendingChamber = null;
        let pendingPresetId = null; // temporary variable to hold choice during custom modal display
        let presetIdToDelete = null; // temporary variable to hold preset ID pending deletion confirmation

        // Daily Checkbox logic to toggle all day checkboxes on/off
        dailyCheckbox.addEventListener('change', () => {
            dayCheckboxes.forEach(cb => {
                cb.checked = dailyCheckbox.checked;
            });
        });

        // Individual day checkboxes toggle change should uncheck "Daily" if one gets unchecked
        dayCheckboxes.forEach(cb => {
            cb.addEventListener('change', () => {
                const allChecked = Array.from(dayCheckboxes).every(box => box.checked);
                dailyCheckbox.checked = allChecked;
            });
        });

        // Saving chamber contents selects it; canceling leaves it unselected.
        pillButtons.forEach(button => {
            button.addEventListener('click', () => {
                pendingChamber = button.getAttribute('data-pill');
                chamberModalTitle.textContent = `${pendingChamber} Contents`;
                chamberContentsInput.value = '';
                savedChamberContents.textContent = chamberContents[pendingChamber]
                    ? `Currently saved: ${chamberContents[pendingChamber]}`
                    : 'No contents saved for this chamber yet.';
                chamberModal.style.display = 'flex';
                chamberContentsInput.focus();
                chamberContentsInput.select();
            });
        });

        saveChamberContentsBtn.addEventListener('click', async () => {
            const contents = chamberContentsInput.value.trim();
            if (!pendingChamber || !contents) {
                showStatus('Enter what is in the chamber before saving.');
                chamberContentsInput.focus();
                return;
            }

            saveChamberContentsBtn.disabled = true;
            try {
                const result = await chamberRequest('POST', {
                    action: 'save',
                    chamber: pendingChamber,
                    contents
                });
                chamberContents = { ...chamberContents, ...result.contents };
                const button = Array.from(pillButtons).find(item => item.getAttribute('data-pill') === pendingChamber);
                if (button) button.classList.add('selected');
                activePreset = null;
                dispenseHistory.unshift(result.record);
                dispenseHistory = dispenseHistory.slice(0, 50);
                if (historyModal.style.display === 'flex') renderHistoryModal();
                chamberModal.style.display = 'none';
                chamberContentsInput.value = '';
                showStatus(`${pendingChamber} contents saved and added to history.`);
                pendingChamber = null;
            } catch (error) {
                showStatus(error.message);
            } finally {
                saveChamberContentsBtn.disabled = false;
            }
        });

        cancelChamberContentsBtn.addEventListener('click', () => {
            cancelChamberEdit();
        });

        chamberContentsInput.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                cancelChamberEdit();
            }
        });

        function cancelChamberEdit() {
            if (pendingChamber) {
                const button = Array.from(pillButtons).find(item => item.getAttribute('data-pill') === pendingChamber);
                if (button) button.classList.remove('selected');
                activePreset = null;
            }
            chamberModal.style.display = 'none';
            chamberContentsInput.value = '';
            pendingChamber = null;
        }

        // Use the account-scoped preset list loaded from the PHP endpoint
        function getPresets() {
            return savedPresets;
        }

        // Save selected chambers with label, time, and checked days
        saveBtn.addEventListener('click', async () => {
            const selectedPills = [];
            pillButtons.forEach(button => {
                if (button.classList.contains('selected')) {
                    selectedPills.push(button.getAttribute('data-pill'));
                }
            });

            if (selectedPills.length === 0) {
                showStatus('Select at least one chamber before saving.');
                return;
            }

            const selectedDays = [];
            dayCheckboxes.forEach(cb => {
                if (cb.checked) {
                    selectedDays.push(cb.value);
                }
            });

            const customName = presetNameInput.value.trim() || `Preset ${getPresets().length + 1}`;
            let newPreset;
            try {
                const result = await presetRequest('POST', {
                    action: 'create',
                    name: customName,
                    time: presetTimeInput.value || '',
                    days: selectedDays,
                    pills: selectedPills
                });
                newPreset = result.preset;
                savedPresets.unshift(newPreset);
            } catch (error) {
                showStatus(error.message);
                return;
            }

            // Clear inputs
            presetNameInput.value = '';
            presetTimeInput.value = '';
            dailyCheckbox.checked = false;
            dayCheckboxes.forEach(cb => cb.checked = false);
            
            setActivePreset(newPreset);
            renderDashboardPresetsList();
            showStatus(`Saved preset "${newPreset.name}"`);
        });

        // Render scrollable list of presets directly on the dashboard container (Without delete button)
        function renderDashboardPresetsList() {
            const presets = getPresets().filter(preset => hiddenDashboardPresets[preset.id] !== true);
            activePresetsContainer.innerHTML = '';

            if (presets.length === 0) {
                activePresetsContainer.innerHTML = '<p id="selectedPresetText" style="color: #7f8c8d; font-style: italic; margin: 5px 0;">None (Manual Selection active)</p>';
                return;
            }

            presets.forEach(preset => {
                const isAutoActive = preset.autoRepeat === true;
                const timeStr = preset.time ? ` @ ${preset.time}` : ' @ No time';
                
                let daysStr = 'No days';
                if (preset.days && preset.days.length === 7) {
                    daysStr = 'Daily';
                } else if (preset.days && preset.days.length > 0) {
                    daysStr = preset.days.join(', ');
                }

                const itemDiv = document.createElement('div');
                itemDiv.style.display = 'flex';
                itemDiv.style.justify = 'space-between';
                itemDiv.style.alignItems = 'center';
                itemDiv.style.background = '#f8f9fa';
                itemDiv.style.padding = '8px 12px';
                itemDiv.style.borderRadius = '6px';
                itemDiv.style.border = activePreset && activePreset.id === preset.id ? '2px solid #3498db' : '1px solid #e2e8f0';
                itemDiv.style.gap = '8px';

                itemDiv.innerHTML = `
                    <div style="flex-grow: 1; text-align: left; cursor: pointer;" onclick="loadPresetToChambers(${preset.id})">
                        <div style="font-weight: 600; font-size: 0.9rem; color: #2c3e50;">${escapeHtml(preset.name)} <span style="font-weight: normal; font-size: 0.8rem; color: #7f8c8d;">(${timeStr} | ${daysStr})</span></div>
                        <div style="font-size: 0.8rem; color: #34495e;">Chambers: ${preset.pills.join(', ')}</div>
                    </div>
                    <div style="display: flex; gap: 6px; align-items: center;">
                        <button class="btn btn-mini" style="padding: 4px 8px; font-size: 0.75rem; background-color: ${isAutoActive ? '#27ae60' : '#e74c3c'}; color: white; border: none; border-radius: 4px; cursor: pointer;" onclick="togglePresetAuto(${preset.id}, event)">
                            ${isAutoActive ? 'Auto: ON' : 'Auto: OFF'}
                        </button>
                        <button class="btn btn-mini" style="padding: 4px 8px; font-size: 0.75rem; background-color: #7f8c8d; color: white; border: none; border-radius: 4px; cursor: pointer;" onclick="removeDashboardPreset(${preset.id}, event)" title="Remove from dashboard">Remove</button>
                    </div>
                `;
                activePresetsContainer.appendChild(itemDiv);
            });
        }

        // Hide a preset from the dashboard without removing it from saved presets
        window.removeDashboardPreset = function(presetId, event) {
            event.stopPropagation();
            hiddenDashboardPresets[presetId] = true;
            localStorage.setItem('hiddenDashboardPresets', JSON.stringify(hiddenDashboardPresets));
            renderDashboardPresetsList();
            showStatus('Preset removed from the dashboard. It remains saved.');
        };

        // Toggle auto-repeat directly from scrollable list view
        window.togglePresetAuto = async function(presetId, event) {
            event.stopPropagation();
            const preset = getPresets().find(item => item.id === presetId);
            if (!preset) return;
            const nextState = !preset.autoRepeat;
            try {
                await presetRequest('POST', { action: 'update_auto', id: presetId, autoRepeat: nextState });
                preset.autoRepeat = nextState;
            } catch (error) {
                showStatus(error.message);
                return;
            }
            renderDashboardPresetsList();
            showStatus(`Auto-repeat updated for preset.`);
        };

        // Prompt custom confirmation modal for deleting a preset (From Select Preset modal)
        window.promptDeletePreset = function(presetId, event) {
            event.stopPropagation();
            presetIdToDelete = presetId;
            const preset = getPresets().find(p => p.id === presetId);
            if (preset) {
                deletePresetConfirmText.innerHTML = `Are you sure you want to delete preset <b>"${escapeHtml(preset.name)}"</b>?`;
                modal.style.display = 'none'; // hide select preset modal if open
                deletePresetConfirmModal.style.display = 'flex';
            }
        };

        // Confirm delete action handler
        confirmDeletePresetYes.addEventListener('click', async () => {
            if (presetIdToDelete !== null) {
                try {
                    await presetRequest('POST', { action: 'delete', id: presetIdToDelete });
                } catch (error) {
                    showStatus(error.message);
                    return;
                }
                savedPresets = savedPresets.filter(preset => preset.id !== presetIdToDelete);
                if (activePreset && activePreset.id === presetIdToDelete) {
                    activePreset = null;
                }
                deletePresetConfirmModal.style.display = 'none';
                presetIdToDelete = null;
                renderPresetsModal();
                renderDashboardPresetsList();
                showStatus(`Preset deleted.`);
            }
        });

        // Cancel delete action handler
        confirmDeletePresetNo.addEventListener('click', () => {
            deletePresetConfirmModal.style.display = 'none';
            presetIdToDelete = null;
        });

        // Load preset chambers onto buttons when clicked from list
        window.loadPresetToChambers = function(presetId) {
            const preset = getPresets().find(p => p.id === presetId);
            if (preset) {
                setActivePreset(preset);
                showStatus(`Loaded preset "${preset.name}" into chambers.`);
            }
        };

        // Update interface buttons & state display
        function setActivePreset(preset) {
            activePreset = preset;
            delete hiddenDashboardPresets[preset.id];
            localStorage.setItem('hiddenDashboardPresets', JSON.stringify(hiddenDashboardPresets));
            renderDashboardPresetsList();

            pillButtons.forEach(button => {
                const pillName = button.getAttribute('data-pill');
                if (preset.pills.includes(pillName)) {
                    button.classList.add('selected');
                } else {
                    button.classList.remove('selected');
                }
            });
        }

        // Shared function to handle dispenser activation output & log history
        async function executeDispenserRun(presetName, pillsArray, triggerType = 'Manual') {
            showStatus(`⚡ DISPENSING: "${presetName}" (${pillsArray.join(', ')})!`);
            try {
                const result = await historyRequest('POST', {
                    action: 'create',
                    name: presetName,
                    pills: pillsArray,
                    contents: Object.fromEntries(
                        pillsArray.filter(chamber => chamberContents[chamber])
                            .map(chamber => [chamber, chamberContents[chamber]])
                    ),
                    type: triggerType
                });
                dispenseHistory.unshift(result.record);
                dispenseHistory = dispenseHistory.slice(0, 50);
                if (historyModal.style.display === 'flex') renderHistoryModal();
            } catch (error) {
                showStatus(`Dispense recorded, but history could not be saved: ${error.message}`);
            }
        }

        // Manual trigger button execution for current selection
        runSelectedBtn.addEventListener('click', () => {
            const currentSelectedPills = [];
            pillButtons.forEach(button => {
                if (button.classList.contains('selected')) {
                    currentSelectedPills.push(button.getAttribute('data-pill'));
                }
            });

            if (currentSelectedPills.length === 0) {
                showStatus('No chambers selected to run!');
                return;
            }

            const nameToRun = activePreset ? activePreset.name : 'Custom Selection';
            executeDispenserRun(nameToRun, currentSelectedPills, 'Manual');
        });

        // Open modal to view/choose saved presets
        findBtn.addEventListener('click', () => {
            renderPresetsModal();
            modal.style.display = 'flex';
        });

        function renderPresetsModal() {
            const presets = getPresets();
            modalPresetList.innerHTML = '';

            if (presets.length === 0) {
                modalPresetList.innerHTML = '<p style="color: #7f8c8d;">No saved schedules found.</p>';
                return;
            }

            presets.forEach(preset => {
                const card = document.createElement('div');
                card.className = 'preset-card';

                const timeLabel = preset.time ? `🕒 ${preset.time}` : '🕒 No time set';
                let daysLabel = 'No days selected';
                if (preset.days && preset.days.length === 7) {
                    daysLabel = 'Daily';
                } else if (preset.days && preset.days.length > 0) {
                    daysLabel = preset.days.join(', ');
                }

                const isAutoActive = preset.autoRepeat === true;
                const autoStatusText = isAutoActive ? '<span style="color: #27ae60; font-weight: bold;">Auto-Repeat: ON</span>' : '<span style="color: #7f8c8d;">Auto-Repeat: OFF</span>';

                card.innerHTML = `
                    <div class="preset-info">
                        <strong>${escapeHtml(preset.name)}</strong>
                        <span>${timeLabel} | Days: ${daysLabel}</span>
                        <span>Chambers: ${preset.pills.join(', ')}</span>
                        ${autoStatusText}
                    </div>
                    <div class="preset-card-actions" style="display: flex; gap: 6px;">
                        <button class="btn btn-mini" onclick="choosePresetModal(${preset.id})">Select</button>
                        <button class="btn btn-mini" style="background-color: #e74c3c; color: white;" onclick="promptDeletePreset(${preset.id}, event)" title="Delete Preset">✕</button>
                    </div>
                `;
                modalPresetList.appendChild(card);
            });
        }

        // History Modal Logic
        viewHistoryBtn.addEventListener('click', async () => {
            historyModal.style.display = 'flex';
            modalHistoryList.innerHTML = '<p style="color: #7f8c8d;">Fetching history...</p>';
            try {
                const result = await historyRequest('GET');
                dispenseHistory = result.history;
                renderHistoryModal();
            } catch (error) {
                modalHistoryList.innerHTML = `<p style="color: #c0392b;">${escapeHtml(error.message)}</p>`;
            }
        });

        function renderHistoryModal() {
            modalHistoryList.innerHTML = '';

            if (dispenseHistory.length === 0) {
                modalHistoryList.innerHTML = '<p style="color: #7f8c8d; text-align: center; padding: 20px 0;">No dispense history recorded yet.</p>';
                return;
            }

            dispenseHistory.forEach(record => {
                const item = document.createElement('div');
                item.className = 'preset-card';
                item.style.flexDirection = 'column';
                item.style.alignItems = 'flex-start';
                item.style.gap = '4px';

                const badgeColor = record.type === 'Auto-Schedule' ? '#27ae60' : '#2980b9';

                const contentsLabel = Object.entries(record.contents || {})
                    .map(([chamber, contents]) => `${escapeHtml(chamber)}: ${escapeHtml(contents)}`)
                    .join(', ');
                item.innerHTML = `
                    <div style="display: flex; justify-content: space-between; width: 100%; align-items: center;">
                        <strong style="color: #2c3e50;">${escapeHtml(record.name)}</strong>
                        <span style="font-size: 0.75rem; background-color: ${badgeColor}; color: white; padding: 2px 6px; border-radius: 4px;">${escapeHtml(record.type)}</span>
                    </div>
                    <span style="font-size: 0.85rem; color: #7f8c8d;">🕒 ${escapeHtml(record.timestamp)}</span>
                    <span style="font-size: 0.9rem; color: #34495e;">Chambers: <b>${record.pills.map(escapeHtml).join(', ')}</b></span>
                    ${contentsLabel ? `<span style="font-size: 0.85rem; color: #34495e;">Contents: ${contentsLabel}</span>` : ''}
                `;
                modalHistoryList.appendChild(item);
            });
        }

        clearHistoryBtn.addEventListener('click', () => {
            clearConfirmModal.style.display = 'flex';
        });

        confirmClearYes.addEventListener('click', async () => {
            try {
                await historyRequest('POST', { action: 'clear' });
                dispenseHistory = [];
                renderHistoryModal();
                clearConfirmModal.style.display = 'none';
                showStatus('Dispense history cleared.');
            } catch (error) {
                showStatus(error.message);
            }
        });

        confirmClearNo.addEventListener('click', () => {
            clearConfirmModal.style.display = 'none';
        });

        closeHistoryBtn.addEventListener('click', () => historyModal.style.display = 'none');

        window.choosePresetModal = function(presetId) {
            pendingPresetId = presetId;
            const preset = getPresets().find(p => p.id === presetId);
            if (preset) {
                const currentStatus = preset.autoRepeat ? "Currently ON" : "Currently OFF";
                autoPromptText.innerHTML = `Manage Auto-Repeat for <b>"${escapeHtml(preset.name)}"</b><br><small style="color:#7f8c8d;">Status: ${currentStatus}</small>`;
                modal.style.display = 'none';
                autoPromptModal.style.display = 'flex';
            }
        };

        autoPromptYes.addEventListener('click', () => {
            finalizePresetChoice(true, 'enabled');
        });

        autoPromptStop.addEventListener('click', () => {
            finalizePresetChoice(false, 'stopped');
        });

        autoPromptNo.addEventListener('click', () => {
            const preset = getPresets().find(p => p.id === pendingPresetId);
            if (preset) {
                setActivePreset(preset);
                showStatus(`Loaded schedule "${preset.name}".`);
            }
            autoPromptModal.style.display = 'none';
            pendingPresetId = null;
        });

        async function finalizePresetChoice(autoRepeatEnabled, actionType) {
            const preset = getPresets().find(p => p.id === pendingPresetId);
            if (preset) {
                try {
                    await presetRequest('POST', {
                        action: 'update_auto',
                        id: preset.id,
                        autoRepeat: autoRepeatEnabled
                    });
                    preset.autoRepeat = autoRepeatEnabled;
                } catch (error) {
                    showStatus(error.message);
                    return;
                }

                setActivePreset(preset);
                renderDashboardPresetsList();
                if (actionType === 'enabled') {
                    showStatus(`Loaded schedule "${preset.name}". Auto-repeat: ON`);
                } else {
                    showStatus(`Loaded schedule "${preset.name}". Auto-repeat stopped (OFF)`);
                }
            }
            autoPromptModal.style.display = 'none';
            pendingPresetId = null;
        }

        closeModalBtn.addEventListener('click', () => modal.style.display = 'none');
        window.addEventListener('click', (e) => {
            if (e.target === chamberModal) {
                cancelChamberEdit();
            }
            if (e.target === modal) modal.style.display = 'none';
            if (e.target === historyModal) historyModal.style.display = 'none';
            if (e.target === autoPromptModal) {
                autoPromptModal.style.display = 'none';
                pendingPresetId = null;
            }
            if (e.target === clearConfirmModal) {
                clearConfirmModal.style.display = 'none';
            }
            if (e.target === deletePresetConfirmModal) {
                deletePresetConfirmModal.style.display = 'none';
                presetIdToDelete = null;
            }
        });

        function showStatus(message) {
            statusMsg.textContent = message;
            setTimeout(() => {
                statusMsg.textContent = '';
            }, 3500);
        }

        function escapeHtml(value) {
            return String(value).replace(/[&<>"']/g, character => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            })[character]);
        }

        loadPresets()
            .then(renderDashboardPresetsList)
            .catch(error => showStatus(error.message));
        loadChamberContents().catch(error => showStatus(error.message));
    </script>
</body>
</html>