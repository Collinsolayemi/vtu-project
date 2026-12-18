<?php
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$image = $download . '&format=png';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?></title>
    <style>
        body { margin: 0; font: 16px/1.5 Arial, sans-serif; color: #172520; background: #f1f4f2; }
        main { max-width: 900px; margin: 0 auto; padding: 16px; }
        h1 { margin: 0 0 12px; font-size: 24px; }
        nav, .pages { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 20px; }
        a { color: #14543e; }
        .pages { margin: 12px 0; }
        img { display: block; width: 100%; height: auto; background: white; margin-top: 12px; }
        [hidden] { display: none !important; }
        @media print { nav, .pages, h1, #status { display: none !important; } main { padding: 0; } }
    </style>
</head>
<body>
<main>
    <h1><?= $escape($title) ?></h1>
    <nav aria-label="Slip actions">
        <a href="<?= $escape($download . '&inline=1') ?>" target="_blank" rel="noopener">Open / Print PDF</a>
        <a href="<?= $escape($download) ?>">Download PDF</a>
        <?= $provider ?? '' ?>
        <a href="<?= $escape($back) ?>">Back to slips</a>
    </nav>
    <?php if ($allowPages ?? false): ?>
        <div class="pages" id="pages" hidden>
            <button id="previous" type="button" disabled>Previous page</button>
            <span id="page-number">Page 1</span>
            <button id="next" type="button">Next page</button>
        </div>
    <?php endif; ?>
    <p id="status" role="status"></p>
    <img id="preview" data-url="<?= $escape($image) ?>" alt="<?= $escape($title) ?>" hidden>
    <noscript><img src="<?= $escape($image) ?>" alt="<?= $escape($title) ?>"></noscript>
</main>
<script>
    const preview = document.getElementById('preview');
    const feedback = document.getElementById('status');
    const pages = document.getElementById('pages');
    const previous = document.getElementById('previous');
    const next = document.getElementById('next');
    let page = 1;
    let objectUrl;
    let end;
    async function showPage(target) {
        if (pages) {
            previous.disabled = true;
            next.disabled = true;
        }
        feedback.textContent = 'Loading preview…';
        try {
            const response = await fetch(preview.dataset.url + '&page=' + target, { cache: 'no-store' });
            if (response.status === 404 && target > page && objectUrl) {
                end = page;
                feedback.textContent = 'You’re on the last page.';
                return;
            }
            if (!response.ok || response.headers.get('Content-Type') !== 'image/png') throw new Error();
            const nextUrl = URL.createObjectURL(await response.blob());
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = nextUrl;
            preview.src = objectUrl;
            preview.hidden = false;
            page = target;
            feedback.textContent = '';
            if (pages) {
                pages.hidden = false;
                document.getElementById('page-number').textContent = 'Page ' + page;
            }
        } catch {
            feedback.textContent = 'The image preview could not be loaded. You can open the PDF above.';
        } finally {
            if (pages) {
                previous.disabled = page <= 1;
                next.disabled = page === end;
            }
        }
    }
    previous?.addEventListener('click', () => showPage(page - 1));
    next?.addEventListener('click', () => showPage(page + 1));
    showPage(1);
</script>
</body>
</html>
