<?php

declare(strict_types=1);

namespace App\Services\Reporting\Guidance;

use App\Services\Reporting\DocumentHeaderLatex;
use App\Services\Reporting\GuidanceFormLatex;

/**
 * LaTeX renderers for Guidance Appointment Slips (GAP-006) and Call Slips (CSP-007), single and 4-up quad.
 */
final class GuidanceSlipLatex
{
    /**
     * Renders Appointment Slip document.
     * Canonical code: F-OGC-GAP-006-00 (in-doc: F-OGC-GRE-GAP-006-00), rev 00, eff 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options Supports layout => 'single' | 'quad' | '4up'
     */
    public static function renderAppointmentSlip(array $snapshot, array $options = []): string
    {
        $data = isset($snapshot['data']) && is_array($snapshot['data'])
            ? array_merge($snapshot, $snapshot['data'])
            : $snapshot;

        $layout = strtolower((string) ($options['layout'] ?? $snapshot['layout'] ?? 'single'));
        $isQuad = in_array($layout, ['quad', '4up', '4-up'], true);

        $instance = (array) ($snapshot['instance'] ?? []);
        $attestation = $options['attestation'] ?? $snapshot['attestation'] ?? null;
        $verificationCode = $options['verification_code'] ?? $snapshot['verification_code'] ?? ($snapshot['verification']['verification_code'] ?? null);
        $isDraft = (bool) ($options['is_draft'] ?? $snapshot['is_draft'] ?? (($instance['status'] ?? '') === 'draft'));

        $num = GuidanceFormLatex::escape((string) ($data['appointment_number'] ?? $instance['instance_number'] ?? $snapshot['instance_number'] ?? ''));
        $name = GuidanceFormLatex::escape((string) ($data['student_name'] ?? ''));
        $id = GuidanceFormLatex::escape((string) ($data['student_id'] ?? ''));
        $course = GuidanceFormLatex::escape((string) ($data['course_year'] ?? ''));
        $contact = GuidanceFormLatex::escape((string) ($data['contact_number'] ?? $data['phone'] ?? ''));
        $date = GuidanceFormLatex::escape((string) ($data['scheduled_date'] ?? $data['appointment_date'] ?? ''));
        $rawTime = (string) ($data['scheduled_time'] ?? $data['appointment_time'] ?? '');
        $time = GuidanceFormLatex::escape($rawTime);
        $counselor = GuidanceFormLatex::escape((string) ($data['counselor_name'] ?? $data['assigned_counselor'] ?? ''));

        $purposeRaw = (string) ($data['purpose'] ?? '');
        $purposeOtherRaw = (string) ($data['purpose_other'] ?? $data['other_purpose'] ?? '');

        $normPurpose = strtolower(str_replace([' ', '-', '/'], '_', trim($purposeRaw)));
        $isPersonalSocial = ($normPurpose === 'personal_social' || $normPurpose === 'counseling');
        $isAcademic = ($normPurpose === 'academic');
        $isCareer = ($normPurpose === 'career');
        $isConsultation = ($normPurpose === 'consultation' || $normPurpose === 'inquiry');
        $isOthers = ($normPurpose === 'others'
            || $normPurpose === 'other'
            || $normPurpose === 'routine_interview'
            || $normPurpose === 'follow_up'
            || $normPurpose === 'intake'
            || (!$isPersonalSocial && !$isAcademic && !$isCareer && !$isConsultation && $normPurpose !== ''));

        $checkPersonalSocial = GuidanceFormLatex::check($isPersonalSocial);
        $checkAcademic = GuidanceFormLatex::check($isAcademic);
        $checkCareer = GuidanceFormLatex::check($isCareer);
        $checkOthers = GuidanceFormLatex::check($isOthers);
        $checkConsultation = GuidanceFormLatex::check($isConsultation);

        $legacyOtherLabel = match ($normPurpose) {
            'routine_interview' => 'Routine Interview',
            'follow_up'         => 'Follow-up',
            'intake'            => 'Intake',
            default             => $purposeRaw,
        };
        $otherText = $purposeOtherRaw !== ''
            ? $purposeOtherRaw
            : ($isOthers && $normPurpose !== 'others' && $normPurpose !== 'other' ? $legacyOtherLabel : '');
        $othersSpecify = ($isOthers && $otherText !== '') ? GuidanceFormLatex::escape($otherText) : '';

        // Preferred schedule slots matching official OGC form
        $schedRaw = trim((string) ($data['preferred_schedule'] ?? ''));
        $normSched = strtolower(str_replace(' ', '', $schedRaw));
        if ($normSched === '' && $rawTime !== '') {
            $ts = strtotime('1970-01-01 ' . trim($rawTime));
            if ($ts !== false) {
                $mins = ((int) date('G', $ts)) * 60 + (int) date('i', $ts);
                if ($mins >= 540 && $mins <= 639) {
                    $normSched = '9:00-10:40am';
                } elseif ($mins >= 640 && $mins <= 700) {
                    $normSched = '10:40-11:40am';
                } elseif ($mins >= 840 && $mins <= 880) {
                    $normSched = '2:00-2:40pm';
                } elseif ($mins >= 900 && $mins <= 940) {
                    $normSched = '3:00-3:40pm';
                }
            }
        }

        $checkSlot1 = GuidanceFormLatex::check($normSched === '9:00-10:40am');
        $checkSlot2 = GuidanceFormLatex::check($normSched === '10:40-11:40am');
        $checkSlot3 = GuidanceFormLatex::check($normSched === '2:00-2:40pm');
        $checkSlot4 = GuidanceFormLatex::check($normSched === '3:00-3:40pm');

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        if ($isQuad) {
            return self::renderAppointmentSlipQuad(
                $num,
                $name,
                $id,
                $course,
                $contact,
                $date,
                $time,
                $counselor,
                $checkPersonalSocial,
                $checkAcademic,
                $checkCareer,
                $checkOthers,
                $othersSpecify,
                $checkConsultation,
                $checkSlot1,
                $checkSlot2,
                $checkSlot3,
                $checkSlot4,
                $verificationCode,
                $attestation,
                $watermark,
                $isDraft
            );
        }

        return self::renderAppointmentSlipSingle(
            $num,
            $name,
            $id,
            $course,
            $contact,
            $date,
            $time,
            $counselor,
            $checkPersonalSocial,
            $checkAcademic,
            $checkCareer,
            $checkOthers,
            $othersSpecify,
            $checkConsultation,
            $checkSlot1,
            $checkSlot2,
            $checkSlot3,
            $checkSlot4,
            $verificationCode,
            $attestation,
            $watermark,
            $isDraft
        );
    }

    private static function renderAppointmentSlipSingle(
        string $num,
        string $name,
        string $id,
        string $course,
        string $contact,
        string $date,
        string $time,
        string $counselor,
        string $checkPersonalSocial,
        string $checkAcademic,
        string $checkCareer,
        string $checkOthers,
        string $othersSpecify,
        string $checkConsultation,
        string $checkSlot1,
        string $checkSlot2,
        string $checkSlot3,
        string $checkSlot4,
        ?string $verificationCode,
        ?array $attestation,
        string $watermark,
        bool $isDraft
    ): string {
        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verification Code:} ' . GuidanceFormLatex::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = '';
        if ($attestation !== null) {
            $signer = GuidanceFormLatex::escape((string) ($attestation['signer_role'] ?? $attestation['signer_name'] ?? 'Counselor'));
            $attDate = GuidanceFormLatex::escape((string) ($attestation['attested_at'] ?? ''));
            $hash = GuidanceFormLatex::escape(substr((string) ($attestation['snapshot_hash'] ?? ''), 0, 16) . '...');
            $attestationBanner = "\\begin{mdframed}[backgroundcolor=gray!10]\n"
                . "\\small \\textbf{Digitally Finalized by:} {$signer} on {$attDate} \\\\\n"
                . "\\textbf{Record Hash (SHA-256):} \\texttt{{$hash}} \\quad \\textbf{Method:} Authenticated Account Attestation\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        } elseif ($isDraft) {
            $attestationBanner = "\\begin{mdframed}[backgroundcolor=orange!10]\n"
                . "\\small \\textbf{ATTENTION:} Unfinalized draft record. Not official without authenticated attestation.\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        }

        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            '\\textbf{Form Code:} F-OGC-GAP-006-00',
            $verificationLine,
            'Page \\thepage\\ of 1'
        );
        $metaLine = '\\textbf{In-Doc Code:} F-OGC-GRE-GAP-006-00 \\quad \\textbf{Revision Number:} 00 \\quad \\textbf{Effectivity Date:} September 1, 2025'
            . ($num !== '' ? " \\quad \\textbf{Appt No:} {$num}" : '');
        $headerContainer = DocumentHeaderLatex::headerContainer(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            'GUIDANCE APPOINTMENT FORM',
            $metaLine
        );
        $dateTimeDisplay = trim($date . ($time !== '' ? ' ' . $time : ''));
        $othersLine = $othersSpecify !== '' ? $othersSpecify : '\\underline{\\hspace{4cm}}';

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

\\noindent\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Date:} & {$dateTimeDisplay} & \\textbf{Appointment No:} & {$num} \\\\ \\hline
\\textbf{Name:} & {$name} & \\textbf{Student ID:} & {$id} \\\\ \\hline
\\textbf{Grade/Course/YR. Level:} & {$course} & \\textbf{Contact Number:} & {$contact} \\\\ \\hline
\\textbf{Assigned Counselor:} & \\multicolumn{3}{l|}{{$counselor}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{1.2em}

\\noindent\\begin{tabularx}{\\textwidth}{|X|X|}
\\hline
\\textbf{Reason:} & \\textbf{Preferred Sched} \\\\ \\hline
\\textbf{A. Counseling/Psychosocial} & {$checkSlot1} 9:00-10:40AM \\\\
\\quad {$checkPersonalSocial} Personal/Social & {$checkSlot2} 10:40-11:40AM \\\\
\\quad {$checkAcademic} Academic & {$checkSlot3} 2:00-2:40PM \\\\
\\quad {$checkCareer} Career & {$checkSlot4} 3:00-3:40PM \\\\
\\quad {$checkOthers} Others please specify: {$othersLine} & \\\\
\\textbf{B.} {$checkConsultation} \\textbf{Consultation} & \\\\ \\hline
\\end{tabularx}\\par\\vspace{1.2em}

\\begin{mdframed}[backgroundcolor=gray!5]
\\small\\textbf{Note:} Please be informed that you will be scheduled 2 days prior to your appointment, except for emergencies.
\\end{mdframed}

\\vfill
\\noindent{\\footnotesize\\textbf{Department Office:} Office of the Guidance Center (OGC) \\hfill \\textbf{Effectivity Date:} September 1, 2025 \\quad \\textbf{Revision Number:} 00}\\par\\vspace{0.3em}
\\begin{center}
\\footnotesize\\textit{CONFIDENTIALITY NOTICE: This document contains strictly privileged psychological/guidance information protected under RA 10173 and professional ethics standards. Unauthorized disclosure or reproduction is strictly prohibited.}
\\end{center}

\\end{document}
LATEX;
    }

    private static function renderAppointmentSlipQuad(
        string $num,
        string $name,
        string $id,
        string $course,
        string $contact,
        string $date,
        string $time,
        string $counselor,
        string $checkPersonalSocial,
        string $checkAcademic,
        string $checkCareer,
        string $checkOthers,
        string $othersSpecify,
        string $checkConsultation,
        string $checkSlot1,
        string $checkSlot2,
        string $checkSlot3,
        string $checkSlot4,
        ?string $verificationCode,
        ?array $attestation,
        string $watermark,
        bool $isDraft
    ): string {
        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verif Code:} ' . GuidanceFormLatex::escape($verificationCode)
            : '\\textbf{Status:} Draft';

        $attestationLine = '';
        if ($attestation !== null) {
            $signer = GuidanceFormLatex::escape((string) ($attestation['signer_role'] ?? 'Counselor'));
            $hash = GuidanceFormLatex::escape(substr((string) ($attestation['snapshot_hash'] ?? ''), 0, 10) . '...');
            $attestationLine = "\\textbf{Attested:} {$signer} ({$hash})";
        } elseif ($isDraft) {
            $attestationLine = "\\textbf{Notice:} Draft preview (Unofficial)";
        } else {
            $attestationLine = "\\textbf{Attestation:} Official Record";
        }

        $quadrant = self::renderAppointmentQuadrant(
            $num,
            $name,
            $id,
            $course,
            $contact,
            $date,
            $time,
            $counselor,
            $checkPersonalSocial,
            $checkAcademic,
            $checkCareer,
            $checkOthers,
            $othersSpecify,
            $checkConsultation,
            $checkSlot1,
            $checkSlot2,
            $checkSlot3,
            $checkSlot4,
            $verificationLine,
            $attestationLine
        );

        $headerColors = DocumentHeaderLatex::colorDefinitions();

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=8mm,top=8mm,bottom=8mm,left=8mm,right=8mm]{geometry}
\\usepackage{amsmath,amssymb}
\\usepackage{graphicx}
\\usepackage{xcolor}
\\usepackage[framemethod=tikz]{mdframed}
\\usepackage{array}
\\usepackage{tabularx}
{$headerColors}
\\pagestyle{empty}
\\setlength{\\parindent}{0pt}
{$watermark}

\\begin{document}

\\noindent
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{6mm}
\\vspace{0pt}
\\centering
\\vbox to 125mm{\\cleaders\\vbox to 4mm{\\vss\\rule{0.5pt}{2mm}\\vss}\\vfill}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}

\\vspace{2mm}
\\noindent\\cleaders\\hbox to 4mm{\\hss\\rule{2mm}{0.5pt}\\hss}\\hfill%
\\quad\\raisebox{-0.2ex}{\\scriptsize - - - - - - \\textbf{CUT ALONG DASHED LINE} - - - - - -}\\quad%
\\cleaders\\hbox to 4mm{\\hss\\rule{2mm}{0.5pt}\\hss}\\hfill\\kern0pt
\\vspace{2mm}

\\noindent
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{6mm}
\\vspace{0pt}
\\centering
\\vbox to 125mm{\\cleaders\\vbox to 4mm{\\vss\\rule{0.5pt}{2mm}\\vss}\\vfill}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}

\\end{document}
LATEX;
    }

    private static function renderAppointmentQuadrant(
        string $num,
        string $name,
        string $id,
        string $course,
        string $contact,
        string $date,
        string $time,
        string $counselor,
        string $checkPersonalSocial,
        string $checkAcademic,
        string $checkCareer,
        string $checkOthers,
        string $othersSpecify,
        string $checkConsultation,
        string $checkSlot1,
        string $checkSlot2,
        string $checkSlot3,
        string $checkSlot4,
        string $verificationLine,
        string $attestationLine
    ): string {
        $quadHeader = DocumentHeaderLatex::compactQuadrantHeader(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            'GUIDANCE APPOINTMENT FORM',
            '\\textbf{F-OGC-GAP-006-00} (\\textbf{In-Doc:} F-OGC-GRE-GAP-006-00) \\enspace \\textbf{Rev:} 00 \\enspace \\textbf{Eff:} 2025-09-01'
        );
        $dateTimeDisplay = trim($date . ($time !== '' ? ' ' . $time : ''));
        $othersLine = $othersSpecify !== '' ? $othersSpecify : '\\underline{\\hspace{2.1cm}}';

        return <<<LATEX
\\begin{mdframed}[linewidth=0.5pt,innerleftmargin=2mm,innerrightmargin=2mm,innertopmargin=2mm,innerbottommargin=2mm]
{$quadHeader}
\\vspace{0.5mm}
\\begin{tabularx}{\\linewidth}{|l|X|l|X|}
\\hline
\\textbf{\\tiny Date:} & {\\tiny {$dateTimeDisplay}} & \\textbf{\\tiny Appt No:} & {\\tiny {$num}} \\\\ \\hline
\\textbf{\\tiny Name:} & {\\tiny {$name}} & \\textbf{\\tiny ID:} & {\\tiny {$id}} \\\\ \\hline
\\textbf{\\tiny Course/Yr:} & {\\tiny {$course}} & \\textbf{\\tiny Contact:} & {\\tiny {$contact}} \\\\ \\hline
\\textbf{\\tiny Counselor:} & \\multicolumn{3}{l|}{\\tiny {$counselor}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{1mm}
\\begin{tabularx}{\\linewidth}{|>{\\tiny}X|>{\\tiny}p{31mm}|}
\\hline
\\textbf{Reason:} & \\textbf{Preferred Sched} \\\\ \\hline
\\textbf{A. Counseling/Psychosocial} & {$checkSlot1} 9:00-10:40AM \\\\
\\enspace {$checkPersonalSocial} Personal/Social & {$checkSlot2} 10:40-11:40AM \\\\
\\enspace {$checkAcademic} Academic & {$checkSlot3} 2:00-2:40PM \\\\
\\enspace {$checkCareer} Career & {$checkSlot4} 3:00-3:40PM \\\\
\\enspace {$checkOthers} Others please specify: {$othersLine} & \\\\
\\textbf{B.} {$checkConsultation} \\textbf{Consultation} & \\\\ \\hline
\\end{tabularx}\\par\\vspace{1mm}
{\\tiny\\textbf{Note:} Please be informed that you will be scheduled 2 days prior to your appointment, except for emergencies.}\\par\\vspace{1mm}
{\\tiny {$verificationLine} \\hfill {$attestationLine}}\\par\\vspace{0.5mm}
{\\tiny\\centering\\textit{Department Office: Office of the Guidance Center (OGC) --- RA 10173}\\par}
\\end{mdframed}
LATEX;
    }

    /**
     * Renders Call Slip document.
     * Canonical code: F-OGC-GSP-CSP-007-00, rev 00, eff 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options Supports layout => 'single' | 'quad' | '4up'
     */
    public static function renderCallSlip(array $snapshot, array $options = []): string
    {
        $data = isset($snapshot['data']) && is_array($snapshot['data'])
            ? array_merge($snapshot, $snapshot['data'])
            : $snapshot;

        $layout = strtolower((string) ($options['layout'] ?? $snapshot['layout'] ?? 'single'));
        $isQuad = in_array($layout, ['quad', '4up', '4-up'], true);

        $instance = (array) ($snapshot['instance'] ?? []);
        $attestation = $options['attestation'] ?? $snapshot['attestation'] ?? null;
        $verificationCode = $options['verification_code'] ?? $snapshot['verification_code'] ?? ($snapshot['verification']['verification_code'] ?? null);
        $isDraft = (bool) ($options['is_draft'] ?? $snapshot['is_draft'] ?? (($instance['status'] ?? '') === 'draft'));

        $num = GuidanceFormLatex::escape((string) ($data['call_slip_number'] ?? $instance['instance_number'] ?? $snapshot['instance_number'] ?? ''));
        $name = GuidanceFormLatex::escape((string) ($data['student_name'] ?? ''));
        $id = GuidanceFormLatex::escape((string) ($data['student_id'] ?? ''));
        $course = GuidanceFormLatex::escape((string) ($data['course_year'] ?? ''));
        $date = GuidanceFormLatex::escape((string) ($data['call_date'] ?? $data['scheduled_date'] ?? ''));
        $time = GuidanceFormLatex::escape((string) ($data['call_time'] ?? $data['scheduled_time'] ?? ''));
        $counselor = GuidanceFormLatex::escape((string) ($data['issuing_counselor_name'] ?? $data['counselor_name'] ?? ''));
        $note = GuidanceFormLatex::escape((string) ($data['note'] ?? $data['delivery_notes'] ?? ''));

        $purposeRaw = (string) ($data['purpose'] ?? '');
        $purposeOtherRaw = (string) ($data['purpose_other'] ?? $data['other_purpose'] ?? '');

        $normPurpose = strtolower(str_replace([' ', '-', '/'], '_', trim($purposeRaw)));
        $isPersonal = ($normPurpose === 'personal_counseling');
        $isCareer = ($normPurpose === 'career_counseling');
        $isAcademic = ($normPurpose === 'academic_counseling');
        $isInterview = ($normPurpose === 'routine_interview' || $normPurpose === 'interview');
        $isTesting = ($normPurpose === 'testing_interpretation' || $normPurpose === 'testing__test_interpretation' || $normPurpose === 'testing_test_interpretation');
        $isOthers = ($normPurpose === 'others' || $normPurpose === 'other' || (!$isPersonal && !$isCareer && !$isAcademic && !$isInterview && !$isTesting && $normPurpose !== ''));

        $checkPersonal = GuidanceFormLatex::check($isPersonal);
        $checkCareer = GuidanceFormLatex::check($isCareer);
        $checkAcademic = GuidanceFormLatex::check($isAcademic);
        $checkInterview = GuidanceFormLatex::check($isInterview);
        $checkTesting = GuidanceFormLatex::check($isTesting);
        $checkOthers = GuidanceFormLatex::check($isOthers);

        $legacyOther = $normPurpose === 'follow_up' ? 'Follow-up' : $purposeRaw;
        $otherText = $purposeOtherRaw !== '' ? $purposeOtherRaw : ($isOthers && $normPurpose !== 'others' && $normPurpose !== 'other' ? $legacyOther : '');
        $othersSpecify = ($isOthers && $otherText !== '') ? GuidanceFormLatex::escape($otherText) : '';

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        if ($isQuad) {
            return self::renderCallSlipQuad(
                $num,
                $name,
                $id,
                $course,
                $date,
                $time,
                $counselor,
                $note,
                $checkPersonal,
                $checkCareer,
                $checkAcademic,
                $checkInterview,
                $checkTesting,
                $checkOthers,
                $othersSpecify,
                $verificationCode,
                $attestation,
                $watermark,
                $isDraft
            );
        }

        return self::renderCallSlipSingle(
            $num,
            $name,
            $id,
            $course,
            $date,
            $time,
            $counselor,
            $note,
            $checkPersonal,
            $checkCareer,
            $checkAcademic,
            $checkInterview,
            $checkTesting,
            $checkOthers,
            $othersSpecify,
            $verificationCode,
            $attestation,
            $watermark,
            $isDraft
        );
    }

    private static function renderCallSlipSingle(
        string $num,
        string $name,
        string $id,
        string $course,
        string $date,
        string $time,
        string $counselor,
        string $note,
        string $checkPersonal,
        string $checkCareer,
        string $checkAcademic,
        string $checkInterview,
        string $checkTesting,
        string $checkOthers,
        string $othersSpecify,
        ?string $verificationCode,
        ?array $attestation,
        string $watermark,
        bool $isDraft
    ): string {
        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verification Code:} ' . GuidanceFormLatex::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = '';
        if ($attestation !== null) {
            $signer = GuidanceFormLatex::escape((string) ($attestation['signer_role'] ?? $attestation['signer_name'] ?? 'Counselor'));
            $attDate = GuidanceFormLatex::escape((string) ($attestation['attested_at'] ?? ''));
            $hash = GuidanceFormLatex::escape(substr((string) ($attestation['snapshot_hash'] ?? ''), 0, 16) . '...');
            $attestationBanner = "\\noindent\\fcolorbox{gray}{gray!10}{\\begin{minipage}{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}\n"
                . "\\small \\textbf{Digitally Finalized by:} {$signer} on {$attDate} \\\\\n"
                . "\\textbf{Record Hash (SHA-256):} \\texttt{{$hash}} \\quad \\textbf{Method:} Authenticated Account Attestation\n"
                . "\\end{minipage}}\\par\\vspace{0.8em}\n";
        } elseif ($isDraft) {
            $attestationBanner = "\\noindent\\fcolorbox{gray}{orange!10}{\\begin{minipage}{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}\n"
                . "\\small \\textbf{ATTENTION:} Unfinalized draft record. Not official without authenticated attestation.\n"
                . "\\end{minipage}}\\par\\vspace{0.8em}\n";
        }

        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            '\\textbf{Form Code:} F-OGC-GSP-CSP-007-00',
            $verificationLine,
            'Page \\thepage\\ of 1'
        );
        $metaLine = '\\textbf{Revision Number:} 00 \\quad \\textbf{Effectivity Date:} September 1, 2025'
            . ($num !== '' ? " \\quad \\textbf{Call Slip No:} {$num}" : '');
        $headerContainer = DocumentHeaderLatex::headerContainer(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            'GUIDANCE CALL SLIP',
            $metaLine
        );
        $dateTimeDisplay = trim($date . ($time !== '' ? ' ' . $time : ''));
        $othersLine = $othersSpecify !== '' ? $othersSpecify : '\\underline{\\hspace{7cm}}';
        $noteDisplay = $note !== '' ? $note : '\\underline{\\hspace{11.5cm}}';

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=18mm,top=20mm,bottom=22mm,headheight=14pt,headsep=6mm]{geometry}
\\usepackage{amsmath,amssymb}
\\usepackage{graphicx}
\\usepackage{xcolor}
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

\\noindent\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Date:} & {$dateTimeDisplay} & \\textbf{Call Slip No:} & {$num} \\\\ \\hline
\\textbf{Name:} & {$name} & \\textbf{Student ID:} & {$id} \\\\ \\hline
\\textbf{Grade/Strand / Course/Yr. Level:} & \\multicolumn{3}{l|}{{$course}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{1em}

\\noindent\\textbf{to see the Guidance Counselor for the following purpose/reason:}\\par\\vspace{0.5em}
\\noindent\\begin{tabular}{l}
{$checkPersonal} Personal Counseling \\\\[0.35em]
{$checkCareer} Career Counseling \\\\[0.35em]
{$checkAcademic} Academic Counseling (INC or etc.) \\\\[0.35em]
{$checkInterview} Interview (Initial, Routine \\& Exit) \\\\[0.35em]
{$checkTesting} Testing/ Test Interpretation \\\\[0.35em]
{$checkOthers} Others: {$othersLine} \\\\
\\end{tabular}\\par\\vspace{1.2em}

\\noindent\\textbf{Note:} {$noteDisplay}\\par\\vspace{2em}

\\noindent\\hfill\\begin{minipage}{6cm}
\\centering
{$counselor}\\\\[0.2em]
\\rule{5.5cm}{0.4pt}\\\\[0.2em]
\\textbf{Guidance Personnel}
\\end{minipage}

\\vfill
\\noindent{\\footnotesize\\textbf{Department Office:} Office of the Guidance Center (OGC) \\hfill \\textbf{Effectivity Date:} September 1, 2025 \\quad \\textbf{Revision Number:} 00}\\par\\vspace{0.3em}
\\begin{center}
\\footnotesize\\textit{CONFIDENTIALITY NOTICE: This document contains strictly privileged psychological/guidance information protected under RA 10173 and professional ethics standards. Unauthorized disclosure or reproduction is strictly prohibited.}
\\end{center}

\\end{document}
LATEX;
    }

    private static function renderCallSlipQuad(
        string $num,
        string $name,
        string $id,
        string $course,
        string $date,
        string $time,
        string $counselor,
        string $note,
        string $checkPersonal,
        string $checkCareer,
        string $checkAcademic,
        string $checkInterview,
        string $checkTesting,
        string $checkOthers,
        string $othersSpecify,
        ?string $verificationCode,
        ?array $attestation,
        string $watermark,
        bool $isDraft
    ): string {
        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verif Code:} ' . GuidanceFormLatex::escape($verificationCode)
            : '\\textbf{Status:} Draft';

        $attestationLine = '';
        if ($attestation !== null) {
            $signer = GuidanceFormLatex::escape((string) ($attestation['signer_role'] ?? 'Counselor'));
            $hash = GuidanceFormLatex::escape(substr((string) ($attestation['snapshot_hash'] ?? ''), 0, 10) . '...');
            $attestationLine = "\\textbf{Attested:} {$signer} ({$hash})";
        } elseif ($isDraft) {
            $attestationLine = "\\textbf{Notice:} Draft preview (Unofficial)";
        } else {
            $attestationLine = "\\textbf{Attestation:} Official Record";
        }

        $quadrant = self::renderCallSlipQuadrant(
            $num,
            $name,
            $id,
            $course,
            $date,
            $time,
            $counselor,
            $note,
            $checkPersonal,
            $checkCareer,
            $checkAcademic,
            $checkInterview,
            $checkTesting,
            $checkOthers,
            $othersSpecify,
            $verificationLine,
            $attestationLine
        );

        $headerColors = DocumentHeaderLatex::colorDefinitions();

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=8mm,top=8mm,bottom=8mm,left=8mm,right=8mm]{geometry}
\\usepackage{amsmath,amssymb}
\\usepackage{graphicx}
\\usepackage{xcolor}
\\usepackage{array}
\\usepackage{tabularx}
{$headerColors}
\\pagestyle{empty}
\\setlength{\\parindent}{0pt}
\\setlength{\\fboxsep}{2mm}
\\setlength{\\fboxrule}{0.5pt}
{$watermark}

\\begin{document}
\\noindent\\begin{minipage}{\\textwidth}

\\noindent
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{6mm}
\\vspace{0pt}
\\centering
\\vbox to 125mm{\\cleaders\\vbox to 4mm{\\vss\\rule{0.5pt}{2mm}\\vss}\\vfill}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}

\\vspace{2mm}
\\noindent\\cleaders\\hbox to 4mm{\\hss\\rule{2mm}{0.5pt}\\hss}\\hfill%
\\quad\\raisebox{-0.2ex}{\\scriptsize - - - - - - \\textbf{CUT ALONG DASHED LINE} - - - - - -}\\quad%
\\cleaders\\hbox to 4mm{\\hss\\rule{2mm}{0.5pt}\\hss}\\hfill\\kern0pt
\\vspace{2mm}

\\noindent
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{6mm}
\\vspace{0pt}
\\centering
\\vbox to 125mm{\\cleaders\\vbox to 4mm{\\vss\\rule{0.5pt}{2mm}\\vss}\\vfill}
\\end{minipage}%
\\hfill%
\\begin{minipage}[t][125mm][t]{93mm}
\\vspace{0pt}
{$quadrant}
\\end{minipage}
\\end{minipage}

\\end{document}
LATEX;
    }

    private static function renderCallSlipQuadrant(
        string $num,
        string $name,
        string $id,
        string $course,
        string $date,
        string $time,
        string $counselor,
        string $note,
        string $checkPersonal,
        string $checkCareer,
        string $checkAcademic,
        string $checkInterview,
        string $checkTesting,
        string $checkOthers,
        string $othersSpecify,
        string $verificationLine,
        string $attestationLine
    ): string {
        $quadHeader = DocumentHeaderLatex::compactQuadrantHeader(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            'GUIDANCE CALL SLIP',
            '\\textbf{F-OGC-GSP-CSP-007-00} \\enspace \\textbf{Rev:} 00 \\enspace \\textbf{Eff:} 2025-09-01'
        );
        $dateTimeDisplay = trim($date . ($time !== '' ? ' ' . $time : ''));
        $othersLine = $othersSpecify !== '' ? $othersSpecify : '\\underline{\\hspace{3.2cm}}';
        $noteDisplay = $note !== '' ? $note : '\\underline{\\hspace{5.8cm}}';

        return <<<LATEX
\\noindent\\fbox{\\begin{minipage}[t]{\\dimexpr\\linewidth-2\\fboxsep-2\\fboxrule\\relax}
{$quadHeader}
\\vspace{0.5mm}
\\begin{tabularx}{\\linewidth}{|l|X|l|X|}
\\hline
\\textbf{\\tiny Date:} & {\\tiny {$dateTimeDisplay}} & \\textbf{\\tiny Slip No:} & {\\tiny {$num}} \\\\ \\hline
\\textbf{\\tiny Name:} & {\\tiny {$name}} & \\textbf{\\tiny ID:} & {\\tiny {$id}} \\\\ \\hline
\\textbf{\\tiny Grade/Course:} & \\multicolumn{3}{l|}{\\tiny {$course}} \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.8mm}
{\\tiny\\textbf{to see the Guidance Counselor for the following purpose/reason:}}\\par\\vspace{0.4mm}
{\\tiny
{$checkPersonal} Personal Counseling \\\\
{$checkCareer} Career Counseling \\\\
{$checkAcademic} Academic Counseling (INC or etc.) \\\\
{$checkInterview} Interview (Initial, Routine \\& Exit) \\\\
{$checkTesting} Testing/ Test Interpretation \\\\
{$checkOthers} Others: {$othersLine}
}\\par\\vspace{0.8mm}
{\\tiny\\textbf{Note:} {$noteDisplay}}\\par\\vspace{1.2mm}
\\noindent\\hfill{\\tiny\\begin{tabular}{c} {$counselor} \\\\ \\hline \\textbf{Guidance Personnel} \\end{tabular}}\\par\\vspace{0.8mm}
{\\tiny {$verificationLine} \\hfill {$attestationLine}}\\par\\vspace{0.4mm}
{\\tiny\\centering\\textit{Department Office: Office of the Guidance Center (OGC) --- RA 10173}\\par}
\\end{minipage}}
LATEX;
    }
}
