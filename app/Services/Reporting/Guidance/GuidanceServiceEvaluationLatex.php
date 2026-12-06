<?php

declare(strict_types=1);

namespace App\Services\Reporting\Guidance;

use App\Services\Reporting\DocumentHeaderLatex;
use App\Services\Reporting\GuidanceFormLatex;

/**
 * LaTeX renderers for Psychosocial Support Evaluation (PEF-008) and Counseling Service Evaluation (CEF-009) forms and aggregate summaries.
 */
final class GuidanceServiceEvaluationLatex
{
    /**
     * Renders Psychosocial Support Evaluation Form (Blank/Preview Template OR Threshold-Safe Aggregate Summary Report).
     * Canonical code: F-OGC-GPS-PEF-008-00, rev 00, eff September 1, 2025 / 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     */
    public static function renderPsychosocialEvaluation(array $snapshot, array $options = []): string
    {
        $dimensions = [
            'rating_clarity' => 'The goal of the psychosocial support session was achieved.',
            'rating_helpfulness' => 'The psychosocial support session was helpful.',
            'rating_welcoming' => 'The guidance personnel were approachable and welcoming.',
            'rating_empathy' => 'The guidance personnel understood and empathized with me.',
            'rating_environment' => 'Confidentiality was kept.',
        ];
        $visitTypeLabels = [
            'walk_in' => 'Voluntarily came / Walk-in',
            'called' => 'Called by Guidance Personnel',
            'referred' => 'Referred',
            'follow_up' => 'Follow-up',
        ];

        return self::renderServiceEvaluationDocument(
            $snapshot,
            $options,
            'F-OGC-GPS-PEF-008-00',
            'Psychosocial Support Evaluation Form',
            'psychosocial_support_evaluation',
            $dimensions,
            'future_visit_willingness',
            'Would you still wish to come and visit your guidance personnel in the future?',
            'Willingness to Visit Again Rate',
            'qualitative_comments',
            true,
            $visitTypeLabels
        );
    }

    /**
     * Renders Counseling Evaluation Form (Blank/Preview Template OR Threshold-Safe Aggregate Summary Report).
     * Canonical code: F-OGC-GCS-CEF-009-00, rev 00, eff September 1, 2025 / 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     */
    public static function renderCounselingEvaluation(array $snapshot, array $options = []): string
    {
        $dimensions = [
            'rating_goal_progress' => 'The goal of the counseling session was achieved.',
            'rating_overall_service' => 'The counseling session was helpful.',
            'rating_rapport' => 'The counselor was approachable and welcoming.',
            'rating_understanding' => 'The counselor understood and empathized with me.',
            'rating_confidentiality_comfort' => 'Confidentiality was kept.',
        ];
        $visitTypeLabels = [
            'walk_in' => 'Voluntarily came / Walk-in',
            'called' => 'Called by Counselor / Counselor-initiated',
            'referred' => 'Referred',
            'follow_up' => 'Follow-up',
        ];

        return self::renderServiceEvaluationDocument(
            $snapshot,
            $options,
            'F-OGC-GCS-CEF-009-00',
            'Counseling Evaluation Form',
            'counseling_evaluation',
            $dimensions,
            'recommend_service',
            'Would you still wish to come and visit your counselor in the future?',
            'Willingness to Visit Again Rate',
            'qualitative_feedback',
            true,
            $visitTypeLabels
        );
    }

    /**
     * Shared LaTeX renderer for Pseudonymous Service Evaluation Forms (PEF-008 & CEF-009).
     * Supports both form-template/preview mode and threshold-safe Aggregate Summary Report mode.
     * Uses only standard pre-installed LaTeX packages for native pdflatex compilation.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @param array<string, string> $dimensions
     * @param array<string, string> $visitTypeLabels
     */
    private static function renderServiceEvaluationDocument(
        array $snapshot,
        array $options,
        string $defaultCode,
        string $defaultTitle,
        string $evaluationTypeKey,
        array $dimensions,
        string $booleanFieldKey,
        string $booleanQuestionText,
        string $booleanAggregateLabel,
        string $commentFieldKey,
        bool $includeVisitTypeSection,
        array $visitTypeLabels = []
    ): string {
        $data = $snapshot;
        if (isset($snapshot['data']) && is_array($snapshot['data'])) {
            $data = array_merge($data, $snapshot['data']);
        }
        if (isset($snapshot['aggregates']) && is_array($snapshot['aggregates'])) {
            $data = array_merge($data, $snapshot['aggregates']);
        }
        if (isset($data['aggregates']) && is_array($data['aggregates'])) {
            $data = array_merge($data, $data['aggregates']);
        }

        $instance = (array) ($snapshot['instance'] ?? []);
        $definition = (array) ($snapshot['definition'] ?? []);
        $revision = (array) ($snapshot['revision'] ?? []);

        $code = GuidanceFormLatex::escape((string) ($definition['form_code'] ?? $data['form_code'] ?? $defaultCode));
        $title = GuidanceFormLatex::escape((string) ($definition['canonical_title'] ?? $data['canonical_title'] ?? $defaultTitle));
        $rev = GuidanceFormLatex::escape((string) ($revision['revision_number'] ?? $data['revision_number'] ?? '00'));

        $effectivityRaw = (string) ($revision['effectivity_date'] ?? $data['effectivity_date'] ?? 'September 1, 2025');
        if ($effectivityRaw === '2025-09-01' || $effectivityRaw === 'September 1, 2025') {
            $effectivity = 'September 1, 2025 (2025-09-01)';
        } else {
            $effectivity = GuidanceFormLatex::escape($effectivityRaw) . ' (September 1, 2025 / 2025-09-01)';
        }

        $verificationCodeRaw = $options['verification_code']
            ?? $snapshot['verification_code']
            ?? ($snapshot['verification']['verification_code'] ?? null)
            ?? $data['verification_code']
            ?? null;
        $verificationCode = ($verificationCodeRaw !== null && trim((string) $verificationCodeRaw) !== '')
            ? GuidanceFormLatex::escape((string) $verificationCodeRaw)
            : 'SYN-DOC-PROVISIONAL';

        $isDraft = (bool) ($options['is_draft']
            ?? $snapshot['is_draft']
            ?? $data['is_draft']
            ?? (($instance['status'] ?? '') === 'draft'));

        // Determine if Aggregate Summary Report mode is active
        $isAggregateMode = array_key_exists('cohort_met', $options)
            || array_key_exists('cohort_met', $snapshot)
            || array_key_exists('cohort_met', $data)
            || array_key_exists('averages', $data)
            || array_key_exists('total_responses', $data)
            || (($options['mode'] ?? $data['mode'] ?? '') === 'aggregate');

        $cohortMet = false;
        if ($isAggregateMode) {
            if (array_key_exists('cohort_met', $options)) {
                $cohortMet = (bool) $options['cohort_met'];
            } elseif (array_key_exists('cohort_met', $data)) {
                $cohortMet = (bool) $data['cohort_met'];
            } elseif (array_key_exists('cohort_met', $snapshot)) {
                $cohortMet = (bool) $snapshot['cohort_met'];
            } elseif (isset($data['total_responses'])) {
                $minReq = (int) ($data['minimum_required'] ?? 5);
                $cohortMet = ((int) $data['total_responses']) >= $minReq;
            } else {
                $cohortMet = is_array($data['averages'] ?? null) && !empty($data['averages']);
            }
        }

        $totalResponses = (int) ($data['total_responses'] ?? ($cohortMet ? 5 : 0));
        $minRequired = (int) ($data['minimum_required'] ?? 5);

        $providerName = GuidanceFormLatex::escape((string) ($data['provider_name']
            ?? $data['counselor_name']
            ?? $data['personnel_name']
            ?? $data['practitioner_name']
            ?? 'Guidance Personnel / Counselor'));
        $academicYear = GuidanceFormLatex::escape((string) ($data['academic_year'] ?? 'All Academic Years'));
        $academicTerm = GuidanceFormLatex::escape((string) ($data['academic_term'] ?? 'All Terms'));
        $reportDate = GuidanceFormLatex::escape((string) ($data['submitted_date'] ?? $data['report_date'] ?? $data['date'] ?? date('Y-m-d')));

        // Visit Type handling (walk_in, called, referred, follow_up)
        if ($visitTypeLabels === []) {
            $visitTypeLabels = [
                'walk_in' => 'Voluntarily came / Walk-in',
                'called' => 'Called by Guidance Personnel / Counselor',
                'referred' => 'Referred',
                'follow_up' => 'Follow-up',
            ];
        }

        $visitTypeBlock = '';
        if ($includeVisitTypeSection || isset($data['visit_type']) || isset($data['visit_type_distribution']) || isset($data['visit_types'])) {
            if ($isAggregateMode) {
                $dist = is_array($data['visit_type_distribution'] ?? null)
                    ? $data['visit_type_distribution']
                    : (is_array($data['visit_types'] ?? null) ? $data['visit_types'] : []);

                $vtRows = '';
                foreach ($visitTypeLabels as $vtKey => $vtLabel) {
                    $escLabel = GuidanceFormLatex::escape($vtLabel);
                    if (!$cohortMet) {
                        $vtVal = 'Withheld (Fewer than ' . $minRequired . ' responses)';
                    } else {
                        $rawCount = $dist[$vtKey] ?? null;
                        $vtVal = $rawCount !== null ? GuidanceFormLatex::escape((string) $rawCount) : 'Recorded in Cohort';
                    }
                    $vtRows .= "\\textbf{{$escLabel}} & {$vtVal} \\\\\n\\hline\n";
                }

                $visitTypeBlock = <<<LATEX
\\vspace{0.5em}
\\noindent{\\bfseries Visit Type Distribution}
\\vspace{0.25em}

\\noindent\\begin{tabularx}{\\textwidth}{|X|c|}
\\hline
\\textbf{Visit Type Category} & \\textbf{Responses} \\\\
\\hline
{$vtRows}\\end{tabularx}
LATEX;
            } else {
                $selectedVt = strtolower(trim((string) ($data['visit_type'] ?? '')));
                $checkWalkIn = GuidanceFormLatex::check($selectedVt === 'walk_in');
                $checkCalled = GuidanceFormLatex::check($selectedVt === 'called');
                $checkReferred = GuidanceFormLatex::check($selectedVt === 'referred');
                $checkFollowUp = GuidanceFormLatex::check($selectedVt === 'follow_up');
                $walkInLabelEsc = GuidanceFormLatex::escape($visitTypeLabels['walk_in'] ?? 'Voluntarily came / Walk-in');
                $calledLabelEsc = GuidanceFormLatex::escape($visitTypeLabels['called'] ?? 'Called by Guidance Personnel');
                $referredLabelEsc = GuidanceFormLatex::escape($visitTypeLabels['referred'] ?? 'Referred');
                $followUpLabelEsc = GuidanceFormLatex::escape($visitTypeLabels['follow_up'] ?? 'Follow-up');

                $visitTypeBlock = <<<LATEX
\\vspace{0.5em}
\\noindent\\textbf{Please check visit type:} \\quad
{$checkWalkIn} {$walkInLabelEsc} \\enspace
{$checkCalled} {$calledLabelEsc} \\\\[0.25em]
\\noindent\\phantom{\\textbf{Please check visit type:} \\quad}
{$checkReferred} {$referredLabelEsc} \\enspace
{$checkFollowUp} {$followUpLabelEsc}
LATEX;
            }
        }

        // Extract individual ratings or aggregate averages
        $rawRatings = is_array($data['ratings'] ?? null) ? $data['ratings'] : [];
        if (empty($rawRatings) && isset($data['ratings_json'])) {
            if (is_string($data['ratings_json'])) {
                $decoded = json_decode($data['ratings_json'], true);
                if (is_array($decoded)) {
                    $rawRatings = $decoded;
                }
            } elseif (is_array($data['ratings_json'])) {
                $rawRatings = $data['ratings_json'];
            }
        }
        $averages = is_array($data['averages'] ?? null) ? $data['averages'] : [];

        $dimensionRows = '';
        $computedSum = 0.0;
        $computedCount = 0;
        $idx = 1;

        foreach ($dimensions as $dimKey => $dimStatement) {
            $escStatement = GuidanceFormLatex::escape($dimStatement);

            if ($isAggregateMode) {
                if (!$cohortMet) {
                    $scoreCell = '\\textbf{SUPPRESSED} (Fewer than ' . $minRequired . ' responses)';
                } else {
                    $rawMean = $averages[$dimKey] ?? $data[$dimKey] ?? $rawRatings[$dimKey] ?? null;
                    if (is_numeric($rawMean)) {
                        $val = (float) $rawMean;
                        $computedSum += $val;
                        $computedCount++;
                        $fmt2 = number_format($val, 2);
                        $scoreCell = "\\textbf{{$fmt2} / 5.00}";
                    } else {
                        $scoreCell = '---';
                    }
                }
                $dimensionRows .= "{$idx} & {$escStatement} & {$scoreCell} \\\\\n\\hline\n";
            } else {
                $selectedScore = $rawRatings[$dimKey] ?? $data[$dimKey] ?? null;
                $selectedInt = is_numeric($selectedScore) ? (int) $selectedScore : null;
                $scaleBoxes = [];
                for ($s = 1; $s <= 5; $s++) {
                    $box = GuidanceFormLatex::check($selectedInt === $s);
                    $scaleBoxes[] = "{$box} {$s}";
                }
                $scaleStr = implode(' \\enspace ', $scaleBoxes);
                $dimensionRows .= "{$idx} & {$escStatement} & {$scaleStr} \\\\\n\\hline\n";
            }
            $idx++;
        }

        // Overall Mean Row in Aggregate Mode
        if ($isAggregateMode) {
            if (!$cohortMet) {
                $overallCell = '\\textbf{SUPPRESSED} (Fewer than ' . $minRequired . ' responses)';
            } else {
                $rawOverall = $averages['overall_mean'] ?? $data['overall_mean'] ?? null;
                if (!is_numeric($rawOverall) && $computedCount > 0) {
                    $rawOverall = $computedSum / $computedCount;
                }
                if (is_numeric($rawOverall)) {
                    $ov = (float) $rawOverall;
                    $ovFmt2 = number_format($ov, 2);
                    $overallCell = "\\textbf{{$ovFmt2} / 5.00}";
                } else {
                    $overallCell = '---';
                }
            }
            $dimensionRows .= "\\multicolumn{2}{|r|}{\\textbf{Overall Mean Rating:}} & {$overallCell} \\\\\n\\hline\n";
        }

        $tableColumnHeader = $isAggregateMode ? 'Mean Rating (1.00--5.00)' : 'Rating Scale (1--5)';

        // Boolean Response (future_visit_willingness / recommend_service)
        $escBoolQuestion = GuidanceFormLatex::escape($booleanQuestionText);
        $escBoolAggLabel = GuidanceFormLatex::escape($booleanAggregateLabel);

        if ($isAggregateMode) {
            if (!$cohortMet) {
                $booleanDisplay = '\\textbf{SUPPRESSED} --- Minimum of ' . $minRequired . ' responses not yet reached.';
            } else {
                $rawRate = $data['boolean_rate']
                    ?? $data[$booleanFieldKey . '_rate']
                    ?? $data[$booleanFieldKey]
                    ?? null;
                if (is_numeric($rawRate)) {
                    $numRate = (float) $rawRate;
                    if ($numRate >= 0.0 && $numRate <= 1.0 && !($numRate == 1.0 && isset($data['boolean_rate']) && $data['boolean_rate'] === 100)) {
                        $pct = $numRate * 100.0;
                    } else {
                        $pct = $numRate;
                    }
                    $pctFmt1 = number_format($pct, 1);
                    $booleanDisplay = "\\textbf{{$pctFmt1}\\%} Affirmative";
                } else {
                    $booleanDisplay = '---';
                }
            }
            $booleanSection = <<<LATEX
\\vspace{0.6em}
\\noindent\\textbf{B. {$escBoolQuestion}}\\\\[0.25em]
\\noindent\\textbf{{$escBoolAggLabel}:} {$booleanDisplay}
LATEX;
        } else {
            $rawBool = $data[$booleanFieldKey] ?? $data['future_visit_willingness'] ?? $data['boolean_response'] ?? null;
            $isYes = ($rawBool === true || $rawBool === 1 || $rawBool === '1' || strtolower((string) $rawBool) === 'yes');
            $isNo = ($rawBool === false || $rawBool === 0 || $rawBool === '0' || strtolower((string) $rawBool) === 'no');
            $checkYes = GuidanceFormLatex::check($isYes);
            $checkNo = GuidanceFormLatex::check($isNo);
            $rawReason = trim((string) ($data['future_visit_reason'] ?? $data['boolean_reason'] ?? ''));
            $reasonDisplay = $rawReason !== ''
                ? GuidanceFormLatex::escape($rawReason)
                : '\\underline{\\hspace{7.5cm}}';

            $booleanSection = <<<LATEX
\\vspace{0.6em}
\\noindent\\textbf{B. {$escBoolQuestion}}\\\\[0.25em]
\\noindent {$checkYes} \\textbf{Yes} \\qquad {$checkNo} \\textbf{No} \\qquad \\textbf{Reason/s why:} {$reasonDisplay}
LATEX;
        }

        // Qualitative Comments / Feedback Section
        if ($isAggregateMode) {
            if (!$cohortMet) {
                $commentsContent = '\\textbf{COHORT SUPPRESSION ACTIVE:} Qualitative comments and feedback are strictly withheld because only '
                    . $totalResponses . ' response(s) have been recorded (minimum required: ' . $minRequired . '). No individual comments are disclosed.';
            } else {
                $rawComments = $data['comments']
                    ?? $data['approved_comments']
                    ?? $data[$commentFieldKey]
                    ?? $data['qualitative_comments']
                    ?? $data['qualitative_feedback']
                    ?? [];
                if (is_string($rawComments)) {
                    $rawComments = trim($rawComments) !== '' ? [$rawComments] : [];
                }
                $approvedList = [];
                if (is_array($rawComments)) {
                    foreach ($rawComments as $cItem) {
                        if (is_string($cItem) && trim($cItem) !== '') {
                            $approvedList[] = GuidanceFormLatex::escape($cItem);
                        } elseif (is_array($cItem)) {
                            $modStatus = strtolower((string) ($cItem['comment_moderation_status'] ?? $cItem['status'] ?? 'approved'));
                            if ($modStatus !== 'approved') {
                                continue;
                            }
                            $cText = (string) ($cItem['comment'] ?? $cItem['text'] ?? $cItem['qualitative_comments'] ?? $cItem['qualitative_feedback'] ?? '');
                            if (trim($cText) !== '') {
                                $approvedList[] = GuidanceFormLatex::escape($cText);
                            }
                        }
                    }
                }
                if (!empty($approvedList)) {
                    $itemsTex = '';
                    foreach ($approvedList as $escapedComment) {
                        $itemsTex .= "  \\item {$escapedComment}\n";
                    }
                    $commentsContent = "\\begin{itemize}\\setlength{\\itemsep}{2pt}\\setlength{\\parskip}{0pt}\n{$itemsTex}\\end{itemize}";
                } else {
                    $commentsContent = '\\textit{No approved qualitative comments recorded for this reporting cohort.}';
                }
            }
        } else {
            $singleComment = (string) ($data[$commentFieldKey]
                ?? $data['qualitative_comments']
                ?? $data['qualitative_feedback']
                ?? $data['comments']
                ?? '');
            if (trim($singleComment) !== '') {
                $commentsContent = GuidanceFormLatex::escape($singleComment);
            } else {
                $commentsContent = "\\vspace{1.2cm}\\noindent\\underline{\\hspace{\\linewidth}}\\\\[0.6em]\\underline{\\hspace{\\linewidth}}";
            }
        }

        // Mode Banner (Aggregate Summary vs Form Template)
        $modeBanner = '';
        if ($isAggregateMode) {
            if ($cohortMet) {
                $modeBanner = <<<LATEX
\\noindent\\fcolorbox{boxborder}{boxbg}{%
\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{%
\\small
\\textbf{AGGREGATE SUMMARY REPORT MODE (Minimum Threshold Met)}\\\\[0.2em]
\\textbf{Provider / Personnel:} {$providerName} \\hfill \\textbf{Total Responses:} {$totalResponses} (Minimum Required: {$minRequired})\\\\
\\textbf{Academic Year / Term:} {$academicYear} / {$academicTerm} \\hfill \\textbf{Report Date:} {$reportDate}
}%
}
\\vspace{0.5em}
LATEX;
            } else {
                $modeBanner = <<<LATEX
\\noindent\\fcolorbox{boxborder}{warnbg}{%
\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{%
\\small
\\textbf{COHORT THRESHOLD SUPPRESSION NOTICE}\\\\[0.2em]
Total evaluation responses ({$totalResponses}) have not reached the minimum anonymity threshold of {$minRequired} responses. To prevent student re-identification and preserve strict pseudonymity, all dimension averages, willingness-to-visit-again rates, and qualitative comments are suppressed.\\\\
\\textbf{Provider / Personnel:} {$providerName} \\hfill \\textbf{Report Date:} {$reportDate}
}%
}
\\vspace{0.5em}
LATEX;
            }
        } else {
            $escEvalTypeLabel = GuidanceFormLatex::escape(GuidanceFormLatex::humanizeFieldLabel($evaluationTypeKey));
            $modeBanner = <<<LATEX
\\noindent\\fcolorbox{boxborder}{boxbg}{%
\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{%
\\small
\\textbf{Personnel / Counselor Evaluated:} {$providerName} \\hfill \\textbf{Date:} {$reportDate}\\\\
\\textbf{Academic Year / Term:} {$academicYear} / {$academicTerm} \\hfill \\textbf{Evaluation Type:} {$escEvalTypeLabel}
}%
}
\\vspace{0.5em}
LATEX;
        }

        // Draft Watermark
        $watermark = $isDraft
            ? "\\begin{tikzpicture}[remember picture,overlay]\n  \\node[rotate=45,scale=4.5,text opacity=0.12,color=gray] at (current page.center) {DRAFT - PREVIEW ONLY};\n\\end{tikzpicture}\n"
            : '';

        $draftNotice = $isDraft
            ? "\\noindent\\fcolorbox{boxborder}{warnbg}{\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{\\footnotesize\\textbf{ATTENTION:} Unfinalized draft preview record. Provisional Draft.}}\\vspace{0.5em}\n"
            : '';

        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            "\\textbf{Form Code:} {$code}",
            "\\textbf{Verification Code:} {$verificationCode}",
            'Page \\thepage'
        );
        $headerContainer = DocumentHeaderLatex::headerContainer(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            $title,
            "\\textbf{Rev:} {$rev} \\quad \\textbf{Effectivity Date:} {$effectivity}"
        );

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=16mm,top=20mm,bottom=20mm,headheight=14pt,headsep=6mm]{geometry}
\\usepackage{amsmath,amssymb}
\\usepackage{xcolor}
\\usepackage{tikz}
\\usepackage{tabularx}
\\usepackage{array}
\\usepackage{graphicx}
\\usepackage{fancyhdr}

\\definecolor{boxbg}{RGB}{248, 249, 251}
\\definecolor{warnbg}{RGB}{254, 246, 235}
\\definecolor{boxborder}{RGB}{200, 208, 218}
{$headerColors}

\\setlength{\\parindent}{0pt}
{$fancy}

\\begin{document}
{$watermark}
% Canonical Metadata: {$defaultCode} | {$defaultTitle} | {$evaluationTypeKey}
{$headerContainer}

{$draftNotice}

\\noindent\\fcolorbox{boxborder}{boxbg}{%
\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{%
\\footnotesize
\\textbf{PRIVACY AND PSEUDONYMITY NOTICE (RA 10173):} In accordance with the Data Privacy Act of 2012 (RA 10173), your evaluation is collected solely for guidance service quality improvement. This evaluation is strictly \\textbf{pseudonymous and cryptographically unlinked} from your student identity (no student ID, personal identifier, session record, or evaluation token is stored with submitted responses). Individual responses are never disclosed to providers; aggregate summaries and moderated qualitative comments are released only when the minimum cohort threshold (\$n \\ge {$minRequired}\$) is met.
}%
}

\\vspace{0.5em}
{$modeBanner}
{$visitTypeBlock}

\\vspace{0.6em}
\\noindent\\textbf{A. Service Quality Rating Dimensions}\\\\[0.2em]
{\\footnotesize\\textit{Rating Scale: 1 --- Not at all \\enspace|\\enspace 2 --- To a lesser extent \\enspace|\\enspace 3 --- To a moderate extent \\enspace|\\enspace 4 --- To a large extent \\enspace|\\enspace 5 --- To the full extent}}
\\vspace{0.3em}

\\noindent\\renewcommand{\\arraystretch}{1.25}
\\begin{tabularx}{\\textwidth}{|c|X|c|}
\\hline
\\textbf{No.} & \\textbf{Evaluation Dimension} & \\textbf{{$tableColumnHeader}} \\\\
\\hline
{$dimensionRows}\\end{tabularx}

{$booleanSection}

\\vspace{0.6em}
\\noindent\\textbf{C. Comments and Suggestions}\\\\[0.3em]
\\noindent\\fcolorbox{boxborder}{white}{%
\\parbox{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}{%
\\small
{$commentsContent}
}%
}

\\vfill
\\hrule
\\vspace{0.4em}
\\noindent{\\footnotesize\\textbf{Verification Code:} {$verificationCode} \\hfill \\textbf{Department Office:} Office of the Guidance Center (OGC)}\\\\
{\\scriptsize\\textit{CONFIDENTIALITY \\& UNLINKABILITY GUARANTEE: Protected under RA 10173. One-time evaluation tokens are cryptographically separated from submitted evaluation rows. Minimum cohort size for aggregate reporting is {$minRequired}.}}

\\end{document}
LATEX;
    }
}
