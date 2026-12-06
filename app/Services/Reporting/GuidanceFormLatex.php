<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Services\Reporting\Guidance\GuidanceClinicalLatex;
use App\Services\Reporting\Guidance\GuidanceServiceEvaluationLatex;
use App\Services\Reporting\Guidance\GuidanceSlipLatex;

final class GuidanceFormLatex
{
    public static function escape(string $value): string
    {
        return LatexReportCompiler::escapeLatex($value);
    }

    public static function escapeLatex(string $value): string
    {
        return LatexReportCompiler::escapeLatex($value);
    }

    public static function check(bool $condition): string
    {
        return $condition ? '$\\boxtimes$' : '$\\square$';
    }

    /**
     * Renders A4 LaTeX document for a guidance form record.
     *
     * @param array<string, mixed> $formInstance
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $revision
     * @param array<string, mixed> $formData Decrypted form values
     * @param array<string, mixed>|null $attestation Digital attestation details
     * @param string|null $verificationCode Non-PII verification code
     * @param bool $isDraft
     */
    public static function render(
        array $formInstance,
        array $definition,
        array $revision,
        array $formData,
        ?array $attestation = null,
        ?string $verificationCode = null,
        bool $isDraft = false
    ): string {
        $key = (string) ($definition['internal_key'] ?? '');
        $code = (string) ($definition['form_code'] ?? '');
        if ($key === 'guidance_appointment_form' || str_contains($code, 'GAP-006')) {
            return self::renderAppointmentSlip([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'guidance_call_slip' || str_contains($code, 'CSP-007')) {
            return self::renderCallSlip([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'psychosocial_support_interview' || str_contains($code, 'PIF-008')) {
            return self::renderPsychosocialInterview([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'psychosocial_support_contact' || str_contains($code, 'PCF-008')) {
            return self::renderPsychosocialContact([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'counseling_contact_sheet' || str_contains($code, 'CCF-009')) {
            return self::renderCounselingContact([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'psychosocial_support_evaluation' || str_contains($code, 'PEF-008')) {
            return self::renderPsychosocialEvaluation([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }
        if ($key === 'counseling_evaluation' || str_contains($code, 'CEF-009')) {
            return self::renderCounselingEvaluation([
                'instance' => $formInstance,
                'definition' => $definition,
                'revision' => $revision,
                'data' => $formData,
                'attestation' => $attestation,
                'verification_code' => $verificationCode,
                'is_draft' => $isDraft,
            ]);
        }

        $title = self::escape((string) ($definition['canonical_title'] ?? 'Controlled Guidance Record'));
        $code = self::escape((string) ($definition['form_code'] ?? 'F-OGC-000-00'));
        $rev = self::escape((string) ($revision['revision_number'] ?? '00'));
        $effectivity = self::escape((string) ($revision['effectivity_date'] ?? 'September 1, 2025'));
        $instanceNum = self::escape((string) ($formInstance['instance_number'] ?? ''));

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        $verificationLine = $verificationCode !== null
            ? '\\textbf{Verification Code:} ' . self::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = '';
        if ($attestation !== null) {
            $signer = self::escape((string) ($attestation['signer_role'] ?? 'Counselor'));
            $date = self::escape((string) ($attestation['attested_at'] ?? ''));
            $hash = self::escape(substr((string) ($attestation['snapshot_hash'] ?? ''), 0, 16) . '...');
            $attestationBanner = "\\begin{mdframed}[backgroundcolor=gray!10]\n"
                . "\\small \\textbf{Digitally Finalized by:} {$signer} on {$date} \\\\\n"
                . "\\textbf{Record Hash (SHA-256):} \\texttt{{$hash}} \\quad \\textbf{Method:} Authenticated Account Attestation\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        } elseif ($isDraft) {
            $attestationBanner = "\\begin{mdframed}[backgroundcolor=orange!10]\n"
                . "\\small \\textbf{ATTENTION:} Unfinalized draft record. Not official without authenticated attestation.\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        }

        // Build dynamic content based on internal key
        $body = self::renderBody($key, $formData);
        $metaLine = "\\textbf{Rev:} {$rev} \\quad \\textbf{Effectivity Date:} {$effectivity}"
            . ($instanceNum !== '' ? " \\quad \\textbf{Instance:} {$instanceNum}" : '');
        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            "\\textbf{Form Code:} {$code}",
            $verificationLine,
            'Page \\thepage\\ of 1'
        );
        $headerContainer = DocumentHeaderLatex::headerContainer(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            $title,
            $metaLine
        );

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=18mm,top=20mm,bottom=22mm,headheight=14pt,headsep=6mm]{geometry}
\\usepackage{amsmath,amssymb}
\\usepackage{graphicx}
\\usepackage{xcolor}
\\usepackage[framemethod=tikz]{mdframed}
\\usepackage{array}
\\usepackage{tabularx}
\\usepackage{fancyhdr}
{$headerColors}
\\setlength{\\parindent}{0pt}
{$fancy}
{$watermark}

\\begin{document}

{$headerContainer}

{$attestationBanner}

{$body}

\\vfill
\\begin{center}
\\footnotesize\\textit{CONFIDENTIALITY NOTICE: This document contains strictly privileged psychological/guidance information protected under RA 10173 and professional ethics standards. Unauthorized disclosure is prohibited.}
\\end{center}

\\end{document}
LATEX;
    }


    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderAppointmentSlip(array $snapshot, array $options = []): string
    {
        return GuidanceSlipLatex::renderAppointmentSlip($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderCallSlip(array $snapshot, array $options = []): string
    {
        return GuidanceSlipLatex::renderCallSlip($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderPsychosocialInterview(array $snapshot, array $options = []): string
    {
        return GuidanceClinicalLatex::renderPsychosocialInterview($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderPsychosocialContact(array $snapshot, array $options = []): string
    {
        return GuidanceClinicalLatex::renderPsychosocialContact($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderCounselingContact(array $snapshot, array $options = []): string
    {
        return GuidanceClinicalLatex::renderCounselingContact($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderPsychosocialEvaluation(array $snapshot, array $options = []): string
    {
        return GuidanceServiceEvaluationLatex::renderPsychosocialEvaluation($snapshot, $options);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $options */
    public static function renderCounselingEvaluation(array $snapshot, array $options = []): string
    {
        return GuidanceServiceEvaluationLatex::renderCounselingEvaluation($snapshot, $options);
    }

    private static function renderBody(string $key, array $data): string
    {
        switch ($key) {
            case 'guidance_general_referral':
                return self::renderGeneralReferral($data);
            case 'guidance_appointment_form':
                return self::renderAppointmentForm($data);
            case 'guidance_call_slip':
                return self::renderCallSlipBody($data);
            case 'psychosocial_support_interview':
                return self::renderInterviewForm($data);
            case 'psychosocial_support_contact':
            case 'counseling_contact_sheet':
                return self::renderContactSheet($data);
            case 'psychosocial_support_evaluation':
                return self::renderEvaluation($data);
            case 'counseling_evaluation':
                return self::renderEvaluation($data);
            default:
                return self::renderGenericFields($data);
        }
    }

    private static function renderGeneralReferral(array $d): string
    {
        $name = self::escape((string) ($d['student_name'] ?? ''));
        $id = self::escape((string) ($d['student_id'] ?? ''));
        $course = self::escape((string) ($d['course_year'] ?? ''));
        $refName = self::escape((string) ($d['referring_name'] ?? ''));
        $refDesigRaw = (string) ($d['referring_designation'] ?? '');
        $refDesigNorm = strtolower(trim($refDesigRaw));
        $refDept = self::escape((string) ($d['referring_department'] ?? ''));
        $contact = self::escape((string) ($d['contact_number'] ?? ''));
        $date = self::escape((string) ($d['referral_date'] ?? ''));
        $time = self::escape((string) ($d['referral_time'] ?? ''));
        $dateTime = trim($date . ($time !== '' ? ' ' . $time : ''));

        $reasons = array_map(static fn ($r): string => (string) $r, (array) ($d['reasons'] ?? []));
        $othersSpec = self::escape((string) ($d['reasons_other_specify'] ?? ''));
        $narrative = self::escape((string) ($d['reasons_narrative'] ?? 'None recorded.'));
        $remarksRaw = trim((string) ($d['remarks'] ?? $d['prior_actions_taken'] ?? ''));
        $remarks = self::escape($remarksRaw !== '' ? $remarksRaw : '---');

        $dateReceived = self::escape((string) ($d['date_received'] ?? ''));
        $respondedDate = self::escape((string) ($d['responded_date'] ?? ''));
        $actionTakenRaw = trim((string) ($d['action_taken'] ?? ''));
        $actionTaken = self::escape($actionTakenRaw !== '' ? $actionTakenRaw : '');

        // Left column (10 official items from 5. F-OGC-GRE-GGR-005-00)
        $cFamily = self::check(in_array('family_concerns', $reasons, true));
        $cPoorSelf = self::check(in_array('poor_self_esteem', $reasons, true));
        $cVictimBully = self::check(in_array('victim_of_bullying', $reasons, true));
        $cVictimPhys = self::check(in_array('victim_of_physical_abuse', $reasons, true));
        $cVictimSex = self::check(in_array('victim_of_sexual_abuse', $reasons, true));
        $cAnger = self::check(in_array('anger_management_issues', $reasons, true));
        $cOutOfTouch = self::check(in_array('out_of_touch_with_reality', $reasons, true));
        $cFear = self::check(in_array('excessive_fear', $reasons, true));
        $cAnxiety = self::check(in_array('excessive_anxiety', $reasons, true));
        $cSadness = self::check(in_array('persistent_sadness', $reasons, true));

        // Right column (10 official items from 5. F-OGC-GRE-GGR-005-00)
        $cSelfHarm = self::check(in_array('self_harming_tendencies', $reasons, true));
        $cAbsenteeism = self::check(in_array('absenteeism', $reasons, true));
        $cTardiness = self::check(in_array('tardiness', $reasons, true));
        $cInattentive = self::check(in_array('inattentiveness', $reasons, true));
        $cDisruptive = self::check(in_array('disruptive_behaviors', $reasons, true));
        $cBullying = self::check(in_array('bullying', $reasons, true));
        $cFighting = self::check(in_array('fighting', $reasons, true));
        $cStealing = self::check(in_array('stealing', $reasons, true));
        $cCheating = self::check(in_array('cheating', $reasons, true));
        $cExtreme = self::check(in_array('extreme_behavioral_changes', $reasons, true));

        $cOthers = self::check(in_array('others', $reasons, true) || $othersSpec !== '');
        $othersLine = $othersSpec !== '' ? $othersSpec : '\\underline{\\hspace{9cm}}';

        // Referrer Designation checkboxes: Adviser, Teacher, Others
        $isAdviser = str_contains($refDesigNorm, 'adviser');
        $isTeacher = !$isAdviser && (str_contains($refDesigNorm, 'teacher') || str_contains($refDesigNorm, 'faculty'));
        $isDesigOther = $refDesigRaw !== '' && !$isAdviser && !$isTeacher;
        $cAdviser = self::check($isAdviser);
        $cTeacher = self::check($isTeacher);
        $cDesigOther = self::check($isDesigOther);
        $desigOtherText = $isDesigOther ? ' (' . self::escape($refDesigRaw) . ')' : '';

        return <<<LATEX
\\noindent\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Department:} & {$refDept} & \\textbf{Date \\& Time:} & {$dateTime} \\\\ \\hline
\\textbf{To:} & \\multicolumn{3}{l|}{The School Counselor/Personnel} \\\\ \\hline
\\textbf{May I refer:} & {$name} & \\textbf{Student / MIS ID:} & {$id} \\\\ \\hline
\\textbf{Course / Year / Grade \\& Section:} & \\multicolumn{3}{l|}{{$course}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.55em}

\\noindent\\textbf{Reason For Referral:}\\par\\vspace{0.25em}
\\noindent\\small
\\begin{tabularx}{\\textwidth}{|X|X|}
\\hline
{$cFamily} Family concerns & {$cSelfHarm} Self-harming tendencies/behaviors \\\\
{$cPoorSelf} Poor Self-esteem & {$cAbsenteeism} Absenteeism \\\\
{$cVictimBully} Victim of bullying & {$cTardiness} Tardiness \\\\
{$cVictimPhys} Victim of physical abuse & {$cInattentive} Inattentiveness \\\\
{$cVictimSex} Victim of sexual abuse & {$cDisruptive} Disruptive behaviors inside the classroom \\\\
{$cAnger} Anger management issues & {$cBullying} Bullying \\\\
{$cOutOfTouch} Student seemed out of touch with reality (e.g., having bizarre thoughts or perceptions) & {$cFighting} Fighting \\\\
{$cFear} Excessive fear & {$cStealing} Stealing \\\\
{$cAnxiety} Excessive anxiety & {$cCheating} Cheating \\\\
{$cSadness} Persistent sadness & {$cExtreme} Extreme behavioral changes \\\\ \\hline
\\multicolumn{2}{|p{\\dimexpr\\textwidth-2\\tabcolsep-2\\arrayrulewidth\\relax}|}{{$cOthers} \\textbf{Others (Please specify):} {$othersLine}} \\\\ \\hline
\\end{tabularx}\\normalsize\\par\\vspace{0.55em}

\\noindent\\textbf{Description of Behavior / Incident Observed:} \\textit{\\footnotesize(Note: You may use an additional sheet of paper if the space is not enough. Please submit this form to the Guidance Center.)}\\par\\vspace{0.25em}
\\begin{mdframed}[backgroundcolor=gray!2]
{$narrative}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{REMARKS:}\\par\\vspace{0.25em}
\\begin{mdframed}[backgroundcolor=gray!2]
{$remarks}
\\end{mdframed}\\par\\vspace{0.6em}

\\noindent\\begin{tabularx}{\\textwidth}{X l}
\\textbf{Signature Over Printed Name:} {$refName} & \\textbf{Contact \\#:} {$contact} \\\\
\\multicolumn{2}{l}{\\textbf{Designation:} {$cAdviser} Adviser \\enspace {$cTeacher} Teacher \\enspace {$cDesigOther} Others{$desigOtherText}} \\\\
\\end{tabularx}\\par\\vspace{0.55em}

\\noindent\\textbf{For School Counselors/Personnel use only}\\par\\vspace{0.2em}
\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Date Received:} & {$dateReceived} & \\textbf{Responded Date:} & {$respondedDate} \\\\ \\hline
\\end{tabularx}
\\vspace{-0.4pt}\\noindent\\begin{tabularx}{\\textwidth}{|l|X|}
\\textbf{Action Taken:} & {$actionTaken} \\\\ \\hline
\\end{tabularx}
LATEX;
    }

    private static function renderAppointmentForm(array $d): string
    {
        $num = self::escape((string) ($d['appointment_number'] ?? ''));
        $name = self::escape((string) ($d['student_name'] ?? ''));
        $id = self::escape((string) ($d['student_id'] ?? ''));
        $course = self::escape((string) ($d['course_year'] ?? ''));
        $contact = self::escape((string) ($d['contact_number'] ?? $d['phone'] ?? ''));
        $date = self::escape((string) ($d['scheduled_date'] ?? ''));
        $time = self::escape((string) ($d['scheduled_time'] ?? ''));
        $counselor = self::escape((string) ($d['counselor_name'] ?? ''));
        $purpose = self::escape((string) ($d['purpose'] ?? ''));
        $prefSched = self::escape((string) ($d['preferred_schedule'] ?? ''));

        return <<<LATEX
\\noindent\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Date:} & {$date} {$time} & \\textbf{Appointment No:} & {$num} \\\\ \\hline
\\textbf{Name:} & {$name} & \\textbf{Student ID:} & {$id} \\\\ \\hline
\\textbf{Grade/Course/YR. Level:} & {$course} & \\textbf{Contact Number:} & {$contact} \\\\ \\hline
\\textbf{Reason:} & {$purpose} & \\textbf{Preferred Sched:} & {$prefSched} \\\\ \\hline
\\textbf{Assigned Counselor:} & \\multicolumn{3}{l|}{{$counselor}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{1em}
\\textbf{Note:} Please be informed that you will be scheduled 2 days prior to your appointment, except for emergencies.
LATEX;
    }

    private static function renderCallSlipBody(array $d): string
    {
        $num = self::escape((string) ($d['call_slip_number'] ?? ''));
        $name = self::escape((string) ($d['student_name'] ?? ''));
        $id = self::escape((string) ($d['student_id'] ?? ''));
        $course = self::escape((string) ($d['course_year'] ?? ''));
        $date = self::escape((string) ($d['call_date'] ?? ''));
        $time = self::escape((string) ($d['call_time'] ?? ''));
        $purpose = self::escape((string) ($d['purpose'] ?? ''));
        $counselor = self::escape((string) ($d['issuing_counselor_name'] ?? ''));
        $note = self::escape((string) ($d['note'] ?? $d['delivery_notes'] ?? ''));

        return <<<LATEX
\\noindent\\textbf{to see the Guidance Counselor for the following purpose/reason:}\\par\\vspace{0.5em}
\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Date:} & {$date} {$time} & \\textbf{Call Slip No:} & {$num} \\\\ \\hline
\\textbf{Name:} & {$name} & \\textbf{Student ID:} & {$id} \\\\ \\hline
\\textbf{Grade/Strand / Course/Yr. Level:} & \\multicolumn{3}{l|}{{$course}} \\\\ \\hline
\\textbf{Purpose:} & {$purpose} & \\textbf{Guidance Personnel:} & {$counselor} \\\\ \\hline
\\textbf{Note:} & \\multicolumn{3}{l|}{{$note}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{1em}
\\noindent\\hfill\\textbf{Guidance Personnel Signature:} \\underline{\\hspace{5.5cm}}
LATEX;
    }

    private static function renderInterviewForm(array $d): string
    {
        $name = self::escape((string) ($d['student_name'] ?? ''));
        $id = self::escape((string) ($d['student_id'] ?? ''));
        $date = self::escape((string) ($d['interview_date'] ?? ''));
        $concerns = self::escape((string) ($d['presenting_concerns'] ?? ''));
        $assessment = self::escape((string) ($d['counselor_assessment'] ?? ''));
        $plan = self::escape((string) ($d['intervention_plan'] ?? ''));

        return <<<LATEX
\\noindent\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Student Name:} & {$name} & \\textbf{Student ID:} & {$id} \\\\ \\hline
\\textbf{Interview Date:} & {$date} & & \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.8em}

\\noindent\\textbf{Presenting Concerns:}\\par
\\begin{mdframed}
{$concerns}
\\end{mdframed}\\par\\vspace{0.8em}

\\noindent\\textbf{Counselor Assessment:}\\par
\\begin{mdframed}
{$assessment}
\\end{mdframed}\\par\\vspace{0.8em}

\\noindent\\textbf{Action \\& Intervention Plan:}\\par
\\begin{mdframed}
{$plan}
\\end{mdframed}
LATEX;
    }

    private static function renderContactSheet(array $d): string
    {
        $sessionNum = self::escape((string) ($d['session_number'] ?? '1'));
        $date = self::escape((string) ($d['session_date'] ?? ''));
        $concerns = self::escape((string) ($d['concerns_discussed'] ?? $d['client_state'] ?? ''));
        $interventions = self::escape((string) ($d['interventions_and_responses'] ?? $d['interventions_used'] ?? ''));
        $plan = self::escape((string) ($d['homework_and_commitments'] ?? $d['action_items'] ?? ''));

        return <<<LATEX
\\noindent\\textbf{Session Number:} {$sessionNum} \\quad \\textbf{Session Date:} {$date}\\par\\vspace{0.8em}

\\noindent\\textbf{Summary of Concerns / Issues Discussed:}\\par
\\begin{mdframed}
{$concerns}
\\end{mdframed}\\par\\vspace{0.8em}

\\noindent\\textbf{Clinical Interventions Used:}\\par
\\begin{mdframed}
{$interventions}
\\end{mdframed}\\par\\vspace{0.8em}

\\noindent\\textbf{Client Insights \\& Action Items:}\\par
\\begin{mdframed}
{$plan}
\\end{mdframed}
LATEX;
    }

    private static function renderEvaluation(array $d): string
    {
        $feedback = self::escape((string) ($d['qualitative_feedback'] ?? $d['qualitative_comments'] ?? ''));

        return <<<LATEX
\\noindent\\textbf{Pseudonymous Service Evaluation Record}\\par
\\textit{Aggregated for quality improvement; no student PII retained in evaluation responses.}\\par\\vspace{0.8em}

\\noindent\\textbf{Student Feedback / Comments:}\\par
\\begin{mdframed}
{$feedback}
\\end{mdframed}
LATEX;
    }

    private static function renderGenericFields(array $d): string
    {
        $lines = [];
        foreach ($d as $key => $val) {
            if (is_scalar($val)) {
                $label = self::humanizeFieldLabel((string) $key);
                $lines[] = '\\textbf{' . self::escape($label) . ':} ' . self::escape((string) $val) . ' \\\\';
            }
        }
        return implode("\n", $lines);
    }

    public static function humanizeFieldLabel(string $key): string
    {
        $normalized = strtolower(trim($key));
        $map = [
            'phq9_score' => 'PHQ-9 Score',
            'gad7_score' => 'GAD-7 Score',
            'risk_level' => 'Risk Level',
            'suicide_risk' => 'Suicide Risk',
            'self_harm_risk' => 'Self-Harm Risk',
            'mood' => 'Mood',
            'affect' => 'Affect',
            'sleep_pattern' => 'Sleep Pattern',
            'psychosocial_support_evaluation' => 'Psychosocial Support Evaluation',
            'counseling_evaluation' => 'Counseling Evaluation',
        ];

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        // Preserve labels that already contain human formatting (spaces, mixed case, slashes).
        if (str_contains($key, ' ') || str_contains($key, '/') || preg_match('/[A-Z]/', $key) === 1) {
            return trim($key);
        }

        $words = preg_split('/[_-]+/', trim($key)) ?: [$key];
        $formatted = [];
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            $upper = strtoupper($word);
            if (in_array($upper, ['ID', 'PHQ9', 'GAD7', 'OGC', 'BMI', 'BP'], true)) {
                $formatted[] = match ($upper) {
                    'PHQ9' => 'PHQ-9',
                    'GAD7' => 'GAD-7',
                    default => $upper,
                };
            } else {
                $formatted[] = ucfirst(strtolower($word));
            }
        }

        return implode(' ', $formatted);
    }

    private static function humanizeScreeningValue(string $key, string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $normalizedKey = strtolower(trim($key));
        if ($normalizedKey === 'risk_level' || str_ends_with($normalizedKey, '_risk')) {
            if ($trimmed === strtolower($trimmed) && preg_match('/^[a-z0-9_-]+$/', $trimmed) === 1) {
                return ucwords(str_replace(['_', '-'], ' ', $trimmed));
            }
        }

        return $trimmed;
    }
}
