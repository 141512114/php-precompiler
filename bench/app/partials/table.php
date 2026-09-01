<table>
    <thead>
    <tr><th>ID</th><th>Name</th><th>Wert</th><th>Markiert</th></tr>
    </thead>
    <tbody>
    <?php foreach ( $rows as $row ): ?>
        <tr>
            <td><?= $row['id']; ?></td>
            <td><?= htmlspecialchars( $row['name'] ); ?></td>
            <td><?= number_format( $row['value'], 2, ',', '.' ); ?></td>
            <td><?= $row['flag'] ? 'ja' : 'nein'; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
