<?php

namespace General\Analysis;

use PhpToken;

/**
 * Ersetzt die dateibezogenen magischen Konstanten durch ihre konkreten Werte.
 *
 *   __DIR__   →  '/var/www/app/views'
 *   __FILE__  →  '/var/www/app/views/head.php'
 *   __LINE__  →  17
 *
 * Warum das erlaubt ist: Diese drei Konstanten hängen ausschließlich davon ab,
 * in welcher Datei und Zeile sie stehen. Beides wissen wir zur Compile-Zeit
 * genau. Sie sind damit der einfachste denkbare Fall von Constant Folding —
 * und der Grund, warum sie bisher eine Einbettung blockiert haben, verschwindet,
 * sobald wir sie vorher auflösen.
 *
 * Warum das auf Token-Ebene passieren muss: Ein textueller Suchen-und-Ersetzen
 * würde auch `"__DIR__"` in einem String oder `// __DIR__` in einem Kommentar
 * treffen. Der Tokenizer liefert T_DIR, T_FILE und T_LINE dagegen ausschließlich
 * dort, wo die Konstante tatsächlich ausgewertet wird.
 *
 * Wichtige Eigenschaft: Die Ersetzung fügt keine Zeilenumbrüche hinzu und
 * entfernt keine. Zeilennummern bleiben deshalb über die gesamte Datei stabil —
 * andernfalls würde ein __LINE__ weiter unten in der Datei falsch aufgelöst.
 *
 * Preis der Auflösung: Das Ergebnis enthält absolute Pfade und ist damit an
 * diesen Ort gebunden. Siehe Konzept vom 25.08.2026, Abschnitt 3.
 */
class MagicConstantResolver
{
    /**
     * Löst die magischen Konstanten in einem Quelltext auf.
     *
     * @param string   $source   Der Quelltext.
     * @param string   $path     Absoluter Pfad der Datei, aus der der Quelltext stammt.
     * @param int|null $replaced Wird mit der Anzahl der Ersetzungen befüllt.
     * @param-out int $replaced
     *
     * @return string Der Quelltext mit aufgelösten Konstanten.
     */
    public function resolve( string $source, string $path, ?int &$replaced = NULL ): string
    {
        $replaced = 0;

        // Ein Pfad mit Zeilenumbruch würde beim Einsetzen die Zeilennummern
        // verschieben. Praktisch kommt das nicht vor — aber wenn doch, lassen
        // wir die Datei lieber unangetastet, als eine falsche Annahme zu treffen.
        if ( preg_match( '/[\r\n]/', $path ) === 1 ) return $source;

        $tokens = PhpToken::tokenize( $source );

        $directory = dirname( $path );

        $output = '';

        foreach ( $tokens as $token ) {

            switch ( $token->id ) {

                case T_DIR:
                    $output .= $this->exportString( $directory );
                    $replaced++;
                    break;

                case T_FILE:
                    $output .= $this->exportString( $path );
                    $replaced++;
                    break;

                case T_LINE:
                    // Bewusst die Zeile im *Original*: Nach dem Einbetten soll
                    // eine Fehlermeldung weiterhin auf die Quelldatei zeigen,
                    // nicht auf die Position im Kompilat.
                    $output .= (string) $token->line;
                    $replaced++;
                    break;

                default:
                    $output .= $token->text;

            }

        }

        return $output;
    }

    /**
     * Zählt die auflösbaren Konstanten, ohne etwas zu verändern.
     */
    public function count( string $source ): int
    {
        $count = 0;

        foreach ( PhpToken::tokenize( $source ) as $token ) {

            if ( $token->id === T_DIR || $token->id === T_FILE || $token->id === T_LINE ) $count++;

        }

        return $count;
    }

    /**
     * Erzeugt ein einfach quotiertes String-Literal.
     *
     * Bewusst nicht var_export(): dessen Ausgabe ist zwar korrekt, aber für
     * Pfade unnötig schwer zu lesen, und wir wollen die Escaping-Regel hier
     * explizit im Blick behalten. In einfachen Anführungszeichen sind genau
     * zwei Zeichen bedeutsam: der Backslash und das Anführungszeichen selbst.
     */
    private function exportString( string $value ): string
    {
        return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value ) . "'";
    }
}
