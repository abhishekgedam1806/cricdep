<?php
require_once 'app/db.php';
try {
    $stmt = $pdo->prepare("UPDATE team_players tp 
        JOIN teams t ON t.id = tp.team_id 
        SET tp.status = 'approved' 
        WHERE t.owner_id = tp.player_id 
          AND tp.role = 'owner' 
          AND (tp.status IS NULL OR tp.status != 'approved')");
    $stmt->execute();
    echo json_encode(['fixed' => $stmt->rowCount(), 'status' => 'ok']);
} catch (PDOException $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
