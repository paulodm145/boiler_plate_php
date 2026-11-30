<?php /** @var array<string, string> $sections */ ?>
<nav class="ds-nav" aria-label="Seções do design system">
    <?php foreach ($sections as $anchor => $label): ?>
        <a class="ds-nav-link" href="#<?= e($anchor) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>
