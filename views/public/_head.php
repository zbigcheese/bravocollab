<?php /** Shared start of the public pages (about, privacy). Expects $title and $lang. */ ?>
<!DOCTYPE html>
<html lang="<?php echo $lang; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="public/img/favicon.png">
    <title><?php echo htmlspecialchars($title); ?></title>
    <style>
        body { margin: 0; background: #f4f5f7; color: #172b4d; font: 16px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        header { background: #f26722; padding: 14px 20px; }
        header a { color: #fff; font-weight: 700; font-size: 18px; text-decoration: none; }
        main { max-width: 720px; margin: 24px auto; padding: 8px 28px 28px; background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        h1 { font-size: 26px; line-height: 1.25; margin: 20px 0 8px; }
        h2 { font-size: 19px; margin: 26px 0 6px; }
        p, ul { margin: 0 0 12px; }
        ul { padding-left: 22px; }
        a { color: #0b5cad; }
        .muted { color: #5e6c84; font-size: 14px; }
        .button { display: inline-block; background: #0b5cad; color: #fff; text-decoration: none; border-radius: 4px; padding: 10px 18px; }
        hr { border: 0; border-top: 1px solid #dfe1e6; margin: 32px 0 8px; }
        footer { max-width: 720px; margin: 0 auto 32px; padding: 0 28px; }
        @media (max-width: 760px) { main { margin: 0; border-radius: 0; padding: 8px 18px 24px; } footer { margin-top: 20px; padding: 0 18px; } }
    </style>
</head>
<body>
<header><a href="index.php?page=about">BravoCollab</a></header>
