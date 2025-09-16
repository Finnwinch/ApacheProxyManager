<?php
session_start();
$proxyFile = '/proxy';

function readProxies($path) {
    if (!file_exists($path)) return [];
    $raw = file_get_contents($path);

    preg_match_all('/(#?\s*<VirtualHost\b[^>]*>.*?<\/VirtualHost>)/is', $raw, $matches);

    $proxies = [];
    foreach ($matches[0] as $index => $block) {
        $enabled = true;
        if (preg_match('/^\s*#/', $block)) {
            $enabled = false;
            $block = preg_replace('/^\s*#\s?/m', '', $block);
        }

        preg_match('/ServerName\s+([^\s]+)/', $block, $sn);
        preg_match('/ProxyPass\s+\/\s+http:\/\/localhost:(\d+)\//', $block, $pt);
        $proxies[] = [
            'id' => $index,
            'content' => trim($block),
            'servername' => $sn[1] ?? 'N/A',
            'port' => $pt[1] ?? 'N/A',
            'enabled' => $enabled,
        ];
    }
    return $proxies;
}

function writeProxies($path, $proxies) {
    $output = "";
    foreach ($proxies as $proxy) {
        $block = trim($proxy['content']);

        $lines = explode("\n", $block);
        $updatedLines = [];

        foreach ($lines as $line) {
            $line = ltrim($line);
            if ($proxy['enabled']) {
                $updatedLines[] = preg_replace('/^#\s?/', '', $line);
            } else {
                $updatedLines[] = '# ' . $line;
            }
        }

        $output .= implode("\n", $updatedLines) . "\n\n";
    }

    file_put_contents($path, $output);
}


$proxies = readProxies($proxyFile);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add'])) {
        $serverName = trim($_POST['server_name']);
        $port = trim($_POST['port']);
        if ($serverName !== '' && is_numeric($port)) {
            $newBlock = <<<EOT
<VirtualHost *:80 *:443>
    ServerName $serverName.wortoone.ca

    RewriteEngine On
    RewriteCond %{HTTPS} !=on
    RewriteRule ^/?(.*) https://%{SERVER_NAME}/$1 [R=301,L]

    SSLEngine on
    SSLCertificateFile /etc/ssl/cert.pem
    SSLCertificateKeyFile /etc/ssl/key.pem

    ProxyPass / http://localhost:$port/
    ProxyPassReverse / http://localhost:$port/
</VirtualHost>
EOT;
            $proxies[] = ['id' => count($proxies), 'content' => $newBlock, 'enabled' => true];
            writeProxies($proxyFile, $proxies);
            header("Location: index.php");
            exit;
        }
    } elseif (isset($_POST['delete'])) {
        $id = intval($_POST['delete']);
        unset($proxies[$id]);
        $proxies = array_values($proxies);
        writeProxies($proxyFile, $proxies);
        header("Location: index.php");
        exit;
    } elseif (isset($_POST['reload_apache'])) {
        $apiUrl = "http://0.0.0.0:8000/exec";
        $apiKey = "7Qqozexd8Guv-7PqTIEPtw~.V8LDppNiO4h|vEd1/23=OSaU";
        $cmd = "sudo a2enmod rewrite && sudo systemctl restart apache2";

        $url = $apiUrl . "?cmd=" . urlencode($cmd);

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "X-API-Key: $apiKey"
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        curl_close($ch);

        if ($curlError) {
            $_SESSION['apache_status'] = "❌ Erreur cURL : " . $curlError;
        } elseif ($httpCode !== 200) {
            $_SESSION['apache_status'] = "❌ Erreur HTTP $httpCode lors de la requête API.";
        } else {
            $data = json_decode($response, true);

            if (isset($data['error'])) {
                $_SESSION['apache_status'] = "❌ Erreur lors du rechargement Apache : " . $data['error'];
            } else {
                $_SESSION['apache_status'] = "✅ Apache rechargé avec succès.";
            }
        }

        header("Location: index.php");
        exit;
    } elseif (isset($_POST['edit'])) {
        $id = intval($_POST['edit_id']);
        $edited = trim($_POST['edit_proxy']);
        if (isset($proxies[$id])) {
            $proxies[$id]['content'] = $edited;
            writeProxies($proxyFile, $proxies);
            header("Location: index.php");
            exit;
        }
    } elseif (isset($_POST['toggle'])) {
        $id = intval($_POST['toggle']);
        if (isset($proxies[$id])) {
            $proxies[$id]['enabled'] = !$proxies[$id]['enabled'];
            writeProxies($proxyFile, $proxies);
            header("Location: index.php");
            exit;
        }
    }
}
?>

<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Proxy Manager</title>
    <style>
        body { font-family: sans-serif; padding: 20px; background: #f2f2f2; }
        textarea { width: 100%; height: 140px; font-family: monospace; display: block; }
        input[type="text"], input[type="number"] { width: 100%; padding: 5px; margin-bottom: 10px; }
        .block { border: 1px solid #ccc; padding: 10px; margin-bottom: 20px; background: #fff; border-radius: 6px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
        button { padding: 6px 12px; margin: 5px 5px 5px 0; }
        .details { display: none; margin-top: 10px; }
        .details.open { display: block; }
        .row { margin-bottom: 10px; }
        .header {
            position: sticky;
            top: 0;
            background: #fff;
            padding: 10px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid #ccc;
            z-index: 1000;
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
        }
        .add-form {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        .add-form input[type="text"],
        .add-form input[type="number"] {
            width: 160px;
            padding: 5px;
        }
        .add-form button {
            padding: 6px 12px;
        }
        .disabled {
            opacity: 0.5;
        }
    </style>
    <script>
        function toggleDetails(id) {
            const details = document.getElementById('details-' + id);
            const toggle = document.getElementById('toggle-' + id);
            details.classList.toggle('open');
            toggle.innerText = details.classList.contains('open') ? 'Cacher' : 'Détails';
        }
        function resetEdit(id) {
            const original = document.getElementById('original-' + id).value;
            document.getElementById('edit-area-' + id).value = original;
        }
        window.addEventListener('DOMContentLoaded', () => {
            const toggle = document.getElementById('themeToggle');
            const body = document.body;
            const saved = localStorage.getItem('theme') || 'light';
            body.classList.toggle('dark', saved === 'dark');
            toggle.innerText = saved === 'dark' ? '☀️' : '🌙';

            toggle.addEventListener('click', () => {
                const isDark = body.classList.toggle('dark');
                toggle.innerText = isDark ? '☀️' : '🌙';
                localStorage.setItem('theme', isDark ? 'dark' : 'light');
            });

        });
        window.addEventListener('DOMContentLoaded', () => {
            const maskToggle = document.getElementById('maskToggle');
            let masked = false;
            const maskText = (text) => text.replace(/wortoone\.ca/gi, '**********');
            const applyMask = () => {
                document.querySelectorAll('.block, textarea, input[type="hidden"]').forEach(el => {
                    if (!el.dataset.original) {
                        el.dataset.original = el.innerHTML || el.value;
                    }
                    if (el.tagName === 'TEXTAREA' || el.type === 'hidden') {
                        el.value = maskText(el.dataset.original);
                    } else {
                        el.innerHTML = maskText(el.dataset.original);
                    }
                });
            };
            const removeMask = () => {
                document.querySelectorAll('.block, textarea, input[type="hidden"]').forEach(el => {
                    if (el.dataset.original) {
                        if (el.tagName === 'TEXTAREA' || el.type === 'hidden') {
                            el.value = el.dataset.original;
                        } else {
                            el.innerHTML = el.dataset.original;
                        }
                    }
                });
            };
            maskToggle.addEventListener('click', () => {
                masked = !masked;
                maskToggle.innerText = masked ? '👁️‍🗨️' : '🎭';
                masked ? applyMask() : removeMask();
            });
        });
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const popup = document.getElementById('popupMessage');
            if (popup) {
                setTimeout(() => {
                    popup.style.opacity = '0';
                    setTimeout(() => popup.remove(), 200);
                }, 3000);
            }
        });
    </script>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php
if (isset($_SESSION['apache_status'])) {
    $message = htmlspecialchars($_SESSION['apache_status']);
    echo "<div id='popupMessage' class='popup-message'>$message</div>";
    unset($_SESSION['apache_status']);
}
?>

<div class="header">
    <div style="display: flex; align-items: row; gap: 10px;">
        <h1 style="margin-left:118px;margin-top:7.5px">ProxyManager</h1>
        <button id="themeToggle" class="theme-toggle" style="font-size: 18px;margin-right:0">🌙</button>
        <button id="maskToggle" style="font-size: 18px; background: transparent;margin-right:0">🎭</button>
        <form method="POST" style="display:inline;">
            <button disabled type="submit" name="reload_apache" value="1" style="font-size: 18px; background: transparent; height: 40px;margin-right:0">🔄</button>
        </form>
    </div>
    <img src="proxy manager.png" width="125" height="125" alt="logo" style="
        position: fixed;
        left: 10px;
        object-fit: contain;
        margin-top: 15px;
        z-index: 1000;
    ">
    <form method="POST" class="add-form" style="display: flex; align-items: center;height: 40px">
        <input type="text" name="server_name" placeholder="sous domaine" required>
        <input type="number" name="port" placeholder="redirection port" required min="8000" max="9999">
        <button type="submit" name="add" value="1" style="margin-bottom: 15px">Ajouter</button>
    </form>
</div>

<div style="margin-top: 30px;">
    <?php foreach ($proxies as $index => $proxy): ?>
        <div class="block <?= $proxy['enabled'] ? '' : 'disabled' ?>">
            <div class="row"><strong>Nom :</strong> <?= htmlspecialchars($proxy['servername']) ?></div>
            <div class="row"><strong>Port :</strong> <?= htmlspecialchars($proxy['port']) ?></div>

            <form method="POST" style="display: inline;">
                <button type="submit" name="toggle" value="<?= $index ?>"
                        style="
                                padding: 6px 12px;
                                border: none;
                                border-radius: 4px;
                                font-weight: bold;
                                cursor: pointer;
                                background-color: <?= $proxy['enabled'] ? '#4caf50' : '#f44336' ?>;
                                color: white;
                                "
                        onmouseover="this.style.opacity=0.85"
                        onmouseout="this.style.opacity=1"
                >
                    <?= $proxy['enabled'] ? 'État Activer' : 'État Désactiver' ?>
                </button>
            </form>


            <button type="button" onclick="toggleDetails(<?= $index ?>)" id="toggle-<?= $index ?>">Détails</button>

            <div class="details" id="details-<?= $index ?>">
                <form method="POST">
                    <textarea name="edit_proxy" id="edit-area-<?= $index ?>"><?= htmlspecialchars($proxy['content']) ?></textarea>
                    <input type="hidden" name="edit_id" value="<?= $index ?>">
                    <input type="hidden" id="original-<?= $index ?>" value="<?= htmlspecialchars($proxy['content']) ?>">
                    <button type="submit" name="edit" value="1">Enregistrer</button>
                    <button type="button" onclick="resetEdit(<?= $index ?>)">Annuler</button>
                    <?php if ($proxy['servername'] !== 'wortoone.ca'): ?>
                        <button type="submit" name="delete" value="<?= $index ?>" onclick="return confirm('Supprimer ce proxy ?');">Supprimer</button>
                    <?php else: ?>
                        <button type="button" disabled title="Impossible de supprimer ce proxy c'est le dns source dude">Non supprimable</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
</div>
</body>
</html>
