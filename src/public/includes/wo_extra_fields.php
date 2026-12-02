<?php
declare(strict_types=1);

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $extraPhone = trim((string) ($_POST['contact_phone'] ?? ''));
    $extraAddress = trim((string) ($_POST['address'] ?? ''));
    $extraImpact = trim((string) ($_POST['impact_level'] ?? ''));
    $extraOccurred = trim((string) ($_POST['occurred_at'] ?? ''));

    $extraLines = [];
    if ($extraPhone !== '') {
        $extraLines[] = "Contact Phone: " . $extraPhone;
    }
    if ($extraAddress !== '') {
        $extraLines[] = "Address / Location: " . $extraAddress;
    }
    if ($extraImpact !== '') {
        $extraLines[] = "Impact Level: " . $extraImpact;
    }
    if ($extraOccurred !== '') {
        $extraLines[] = "Occurred At: " . str_replace('T', ' ', $extraOccurred);
    }

    if (!empty($extraLines)) {
        $extraBlock = "\n\n[Additional Info]\n" . implode("\n", $extraLines);
        foreach (['description', 'detail', 'details', 'notes'] as $k) {
            if (isset($_POST[$k]) && is_string($_POST[$k])) {
                if (strpos($_POST[$k], '[Additional Info]') === false) {
                    $_POST[$k] = trim($_POST[$k]) . $extraBlock;
                }
            }
        }
        if (!isset($_POST['description'])) {
            $_POST['description'] = ltrim($extraBlock);
        }
    }
}