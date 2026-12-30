<?php
// includes/logger.php
/**
 * Site-wide Database Logging System
 * Replaces error_log() with database storage
 */

/**
 * Main logging function
 * 
 * @param string $level    DEBUG|INFO|WARNING|ERROR|CRITICAL
 * @param string $category Category prefix, e.g., 'BOOKING', 'CALENDAR'
 * @param string $message  Log message
 * @param array  $context  Additional context data (optional)
 */
function logMessage(string $level, string $category, string $message, array $context = [])
{
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO system_logs (timestamp, level, category, message, user_id, ip_address, url, context)
            VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            strtoupper($level),
            strtoupper($category),
            $message,
            $_SESSION['user_id'] ?? null,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['REQUEST_URI'] ?? null,
            !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE) : null
        ]);
        
    } catch (PDOException $e) {
        // Fallback: if database logging fails, use PHP error log
        error_log("Logger DB failed: " . $e->getMessage() . " | Original: [$level] $category: $message");
    }
}

/**
 * Log DEBUG level message
 */
function logDebug(string $category, string $message, array $context = [])
{
    logMessage('DEBUG', $category, $message, $context);
}

/**
 * Log INFO level message
 */
function logInfo(string $category, string $message, array $context = [])
{
    logMessage('INFO', $category, $message, $context);
}

/**
 * Log WARNING level message
 */
function logWarning(string $category, string $message, array $context = [])
{
    logMessage('WARNING', $category, $message, $context);
}

/**
 * Log ERROR level message
 */
function logError(string $category, string $message, array $context = [])
{
    logMessage('ERROR', $category, $message, $context);
}

/**
 * Log CRITICAL level message
 */
function logCritical(string $category, string $message, array $context = [])
{
    logMessage('CRITICAL', $category, $message, $context);
}

/**
 * Deletes system logs older than the "Keep System Logs" number of days (Services → System Variables), once per login
 * session and day. 0 keeps everything.
 * Used by: dashboard/index.php
 */
function cleanOldLogs(PDO $pdo): void
{
    $today = date('Y-m-d');
    if (($_SESSION['logs_cleaned_on'] ?? '') === $today) {
        return;
    }
    $_SESSION['logs_cleaned_on'] = $today;

    $days = (int) getSystemVariable($pdo, 'log_days_to_keep');
    if ($days <= 0) {
        return;
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM system_logs WHERE timestamp < DATE_SUB(NOW(), INTERVAL ? DAY)');
        $stmt->execute([$days]);
        if ($stmt->rowCount() > 0) {
            logInfo('LOGS', 'Old system logs deleted', ['deleted' => $stmt->rowCount(), 'older_than_days' => $days]);
        }
    } catch (PDOException $e) {
        logError('LOGS', 'Failed to delete old system logs', ['error' => $e->getMessage()]);
    }
}
