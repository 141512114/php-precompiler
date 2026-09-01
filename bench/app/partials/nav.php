<nav>
    <ul>
        <?php foreach ( [ 'Start', 'Berichte', 'Einstellungen' ] as $item ): ?>
            <li><a href="#<?= strtolower( $item ); ?>"><?= $item; ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>
