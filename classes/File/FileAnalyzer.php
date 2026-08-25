<?php

namespace General\File;

use General\Analysis\FileFacts;
use General\Analysis\SourceRepository;
use General\Compile\Compiler;
use General\Compile\CompileResult;
use General\Compile\CompileStatus;
use General\File\Include\FileInclude;

/**
 * Analysiert PHP-Dateien auf include/require-Statements.
 *
 * Diese Klasse ist inzwischen nur noch eine dünne Schicht: Die Analyse liegt im
 * TokenScanner, das Zusammensetzen im Compiler. Sie bleibt bestehen, damit die
 * bisherigen Aufrufer (File, FileRepository, index.php) unverändert weiterlaufen.
 *
 * Vorher wurde hier mit einem regulären Ausdruck gearbeitet. Das war aus drei
 * Gründen nicht haltbar: Der Regex fand Includes auch in Kommentaren und Strings,
 * er kannte den syntaktischen Kontext nicht, und er konnte dynamische Pfade weder
 * erkennen noch ablehnen.
 */
class FileAnalyzer
{
    private SourceRepository $sources;
    private Compiler         $compiler;

    public function __construct( ?SourceRepository $sources = NULL, ?Compiler $compiler = NULL )
    {
        $this->sources  = $sources ?? new SourceRepository();
        $this->compiler = $compiler ?? new Compiler( $this->sources );
    }

    /**
     * Findet alle include/require-Statements einer Datei.
     *
     * @param string $file Pfad zur Datei, die analysiert werden soll.
     *
     * @return FileInclude[] Array mit allen gefundenen Include-Statements. Leeres Array, wenn keine gefunden wurden.
     */
    public function findIncludes( string $file ): array
    {
        $facts = $this->sources->get( $file )?->getFacts();

        return $facts?->getIncludes() ?? [];
    }

    /**
     * Setzt eine Datei mit ihren sicher einbettbaren Includes zusammen.
     *
     * Anders als früher wird nicht mehr blind jedes Include ersetzt, sondern nur
     * das, was der InlineSafetyChecker freigibt. Der Rest bleibt unangetastet und
     * funktioniert zur Laufzeit wie zuvor.
     *
     * @param File        $file     Die zu verarbeitende Datei.
     * @param string|null $basePath Optionaler Basis-Pfad, der für relative Includes als Ausgangspunkt dient.
     *
     * @return string|false Der zusammengesetzte Inhalt, oder FALSE bei einem Fehler.
     */
    public function replaceIncludesWithContent( File $file, ?string $basePath = NULL ): string|false
    {
        $path = $file->getPath();

        if ( !is_file( $path ) ) return FALSE;

        $result = $this->compiler->compile( $path );

        // Nicht eingebettete Includes sind kein Fehlschlag — das Ergebnis wird
        // ganz normal zurückgegeben. Selbst ein ungültiges Kompilat führt nicht
        // hierher: der Compiler fällt dann intern auf die unveränderte Quelle
        // zurück. FALSE bleibt allein dem Fall vorbehalten, dass schon die
        // Quelldatei nicht parsebar ist — da gibt es nichts auszuliefern.
        if ( $result->getStatus() === CompileStatus::SOURCE_INVALID ) return FALSE;

        return $result->getContent();
    }

    /**
     * Liefert das vollständige Analyse-Ergebnis einer Datei.
     *
     * @param string $file Pfad zur Datei, die analysiert werden soll.
     *
     * @return FileFacts|null NULL, wenn die Datei nicht existiert oder nicht analysiert werden konnte.
     */
    public function scan( string $file ): ?FileFacts
    {
        return $this->sources->get( $file )?->getFacts();
    }

    /**
     * Kompiliert eine Datei und liefert das ausführliche Ergebnis
     * inklusive Protokoll darüber, was eingebettet wurde und was nicht.
     */
    public function compile( string $file ): CompileResult
    {
        return $this->compiler->compile( $file );
    }
}
