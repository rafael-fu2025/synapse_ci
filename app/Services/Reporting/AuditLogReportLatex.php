<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Services\Audit\AuditExplorerQuery;
use App\Services\Scheduling\SchedulingClock;

/** Server-owned LaTeX template for hard-copy Audit Chain Ledger PDF exports. */
final class AuditLogReportLatex
{
    /**
     * @param list<array<string, mixed>> $events
     * @param array<string, string> $filters
     * @param array{valid: bool, verified_count: int, broken_id: ?int} $chainStatus
     */
    public static function source(array $events, array $filters, array $chainStatus): string
    {
        $e = static fn (string $v): string => LatexReportCompiler::escapeLatex($v);
        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $generatedAt = SchedulingClock::now()->format('M j, Y g:i A') . ' (Asia/Manila)';

        $filterParts = [];
        if (($filters['module'] ?? '') !== '') {
            $label = AuditExplorerQuery::MODULES[$filters['module']] ?? $filters['module'];
            $filterParts[] = 'Module: ' . $label;
        }
        foreach (['event_type' => 'Event', 'action' => 'Action', 'entity_type' => 'Entity', 'entity_id' => 'Entity ID', 'actor_user_id' => 'Actor ID'] as $k => $lbl) {
            if (($filters[$k] ?? '') !== '') {
                $filterParts[] = $lbl . ': ' . $filters[$k];
            }
        }
        if (($filters['from'] ?? '') !== '' || ($filters['to'] ?? '') !== '') {
            $filterParts[] = 'Dates: ' . ($filters['from'] ?: 'Start') . ' to ' . ($filters['to'] ?: 'Present');
        }
        $filterSummary = $filterParts !== [] ? implode(' | ', $filterParts) : 'All tenant audit events (unfiltered)';
        $chainText = $chainStatus['valid']
            ? 'VERIFIED (' . number_format((int) $chainStatus['verified_count']) . ' SHA-256 chained blocks)'
            : 'INTEGRITY ALERT (broken at block #' . (string) ($chainStatus['broken_id'] ?? '?') . ')';

        $rowsTex = '';
        if ($events === []) {
            $rowsTex = "\\multicolumn{6}{c}{\\textit{No audit events matched the selected filters.}} \\\\\n";
        } else {
            foreach ($events as $row) {
                $id = '#' . (string) ($row['id'] ?? '');
                $occurred = SchedulingClock::formatManilaSafe((string) ($row['occurred_at'] ?? ''), 'm/d/Y g:i A', (string) ($row['occurred_at'] ?? ''));
                $eventType = (string) ($row['event_type'] ?? '');
                $action = (string) ($row['action'] ?? '');
                $entity = trim((string) ($row['entity_type'] ?? '') . ' #' . (string) ($row['entity_id'] ?? ''));
                $actor = trim((string) ($row['actor_name'] ?? ''));
                if ($actor === '') {
                    $actor = !empty($row['actor_user_id']) ? 'User #' . (string) $row['actor_user_id'] : 'System';
                }
                if (!empty($row['actor_role'])) {
                    $actor .= ' (' . (string) $row['actor_role'] . ')';
                }
                $hash = substr((string) ($row['curr_hash'] ?? ''), 0, 12);

                $rowsTex .= sprintf(
                    "\\texttt{%s} & %s & \\texttt{%s}\\newline\\textcolor{DocMuted}{\\scriptsize %s} & %s & %s & \\texttt{%s} \\\\\n\\hline\n",
                    $e($id),
                    $e($occurred),
                    $e($eventType),
                    $e($action),
                    $e($entity),
                    $e($actor),
                    $e($hash)
                );
            }
        }

        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Governance \\& Compliance',
            '\\textbf{Report:} Cryptographic Audit Ledger Export',
            '\\textbf{Issued via SYNAPSE} \\quad \\textit{Foundation University --- Immutable SHA-256 Audit Trail}',
            'Page \\thepage{}'
        );

        $countLabel = number_format(count($events));
        $eGenerated = $e($generatedAt);
        $eFilters = $e($filterSummary);
        $eChain = $e($chainText);

        return <<<TEX
\\documentclass[9pt,a4paper,landscape]{article}
\\pdfminorversion=4
\\usepackage[top=18mm,bottom=18mm,left=14mm,right=14mm,headheight=14pt,headsep=4mm]{geometry}
\\usepackage[T1]{fontenc}
\\IfFileExists{t1ptm.fd}{\\renewcommand{\\rmdefault}{ptm}}{\\renewcommand{\\rmdefault}{utm}}
\\usepackage{graphicx,xcolor,longtable,array,fancyhdr}
{$headerColors}
\\color{DocInk}
\\setlength{\\parindent}{0pt}
\\setlength{\\parskip}{4pt}
\\renewcommand{\\arraystretch}{1.25}
\\pdfinfo{/Title (SYNAPSE Cryptographic Audit Ledger Export) /Author (Foundation University)}
{$fancy}
\\begin{document}
\\pagestyle{fancy}
{\\setlength{\\fboxsep}{3mm}\\setlength{\\fboxrule}{0.6pt}%
\\noindent\\fcolorbox{HeaderBorder}{HeaderBg}{%
\\begin{minipage}{\\dimexpr\\textwidth-2\\fboxsep-2\\fboxrule\\relax}
  \\begin{minipage}[c]{16mm}
    \\centering\\IfFileExists{university-seal.png}{\\includegraphics[width=14mm,height=14mm,keepaspectratio]{university-seal.png}}{\\vspace{14mm}}
  \\end{minipage}\\hspace{2mm}%
  \\begin{minipage}{\\dimexpr\\linewidth-22mm\\relax}
    {\\normalsize\\bfseries\\color{FuMaroon} FOUNDATION UNIVERSITY}\\par
    {\\large\\bfseries\\color{DocInk} Cryptographic Audit Chain Ledger Export}\\par
    {\\footnotesize\\color{DocMuted} \\textbf{Generated:} {$eGenerated} \\quad|\\quad \\textbf{Chain Integrity:} {$eChain} \\quad|\\quad \\textbf{Records:} {$countLabel} (max 500)}\\par
    {\\footnotesize\\color{DocMuted} \\textbf{Filters:} {$eFilters}}
  \\end{minipage}
\\end{minipage}}}

\\vspace{4mm}
\\begin{longtable}{|p{14mm}|p{31mm}|p{68mm}|p{46mm}|p{52mm}|p{24mm}|}
\\hline
\\textbf{Block} & \\textbf{Timestamp (PHT)} & \\textbf{Event / Action} & \\textbf{Entity} & \\textbf{Actor} & \\textbf{SHA-256} \\\\
\\hline
\\endfirsthead
\\hline
\\textbf{Block} & \\textbf{Timestamp (PHT)} & \\textbf{Event / Action} & \\textbf{Entity} & \\textbf{Actor} & \\textbf{SHA-256} \\\\
\\hline
\\endhead
\\hline
\\multicolumn{6}{r}{\\scriptsize\\color{DocMuted} Continued on next page} \\\\
\\endfoot
\\hline
\\endlastfoot
{$rowsTex}
\\end{longtable}
\\end{document}
TEX;
    }
}
