<?php

declare(strict_types=1);

namespace App\Services\Reporting\Guidance;

use App\Services\Reporting\DocumentHeaderLatex;
use App\Services\Reporting\GuidanceFormLatex;

/**
 * LaTeX renderers for Psychosocial Interview (PIF-008), Psychosocial Contact (PCF-008), Counseling Contact Sheet (CCF-009), and attestation stamps.
 */
final class GuidanceClinicalLatex
{
    /**
     * Renders Psychosocial Support Interview Form.
     * Canonical code: F-OGC-GPS-PIF-008-00, rev 00, eff 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     */
    public static function renderPsychosocialInterview(array $snapshot, array $options = []): string
    {
        $data = isset($snapshot['data']) && is_array($snapshot['data'])
            ? array_merge($snapshot, $snapshot['data'])
            : $snapshot;

        $instance = (array) ($snapshot['instance'] ?? []);
        $definition = (array) ($snapshot['definition'] ?? []);
        $revision = (array) ($snapshot['revision'] ?? []);

        [$authorAttestation, $cosignerAttestation] = self::resolveAttestations($snapshot, $options);
        $verificationCode = $options['verification_code'] ?? $snapshot['verification_code'] ?? ($snapshot['verification']['verification_code'] ?? null);
        $isDraft = (bool) ($options['is_draft'] ?? $snapshot['is_draft'] ?? (($instance['status'] ?? '') === 'draft'));

        $code = GuidanceFormLatex::escape((string) ($definition['form_code'] ?? 'F-OGC-GPS-PIF-008-00'));
        $title = GuidanceFormLatex::escape((string) ($definition['canonical_title'] ?? 'Psychosocial Support Interview Form'));
        $rev = GuidanceFormLatex::escape((string) ($revision['revision_number'] ?? '00'));

        $effectivityRaw = (string) ($revision['effectivity_date'] ?? 'September 1, 2025');
        if ($effectivityRaw === '2025-09-01' || $effectivityRaw === 'September 1, 2025') {
            $effectivity = 'September 1, 2025 (2025-09-01)';
        } else {
            $effectivity = GuidanceFormLatex::escape($effectivityRaw);
        }

        $instanceNum = GuidanceFormLatex::escape((string) ($instance['instance_number'] ?? $snapshot['instance_number'] ?? $data['instance_number'] ?? ''));

        $name = GuidanceFormLatex::escape((string) ($data['student_name'] ?? $data['name'] ?? ''));
        $id = GuidanceFormLatex::escape((string) ($data['student_id'] ?? $data['id'] ?? ''));
        $course = GuidanceFormLatex::escape((string) ($data['course_year'] ?? $data['course'] ?? $data['grade_strand_course'] ?? ''));
        $date = GuidanceFormLatex::escape((string) ($data['interview_date'] ?? $data['scheduled_date'] ?? $data['date'] ?? ''));
        $time = GuidanceFormLatex::escape((string) ($data['interview_time'] ?? $data['time'] ?? ''));
        $dateTimeDisplay = trim($date . ($time !== '' ? ' ' . $time : ''));

        $clientTypeRaw = strtolower((string) ($data['client_type'] ?? $data['type_of_client'] ?? ''));
        $isWalkIn = str_contains($clientTypeRaw, 'walk');
        $isFollowUp = str_contains($clientTypeRaw, 'follow');
        $isReferral = str_contains($clientTypeRaw, 'refer');

        $checkWalkIn = GuidanceFormLatex::check($isWalkIn);
        $checkFollowUp = GuidanceFormLatex::check($isFollowUp);
        $checkReferral = GuidanceFormLatex::check($isReferral);

        $consentChecked = !empty($data['privacy_consent_acknowledged']);
        $checkConsent = GuidanceFormLatex::check($consentChecked);

        // Q1: Issues / Concerns
        $concernsRaw = (string) ($data['presenting_concerns'] ?? $data['issues_concerns'] ?? $data['concerns'] ?? '');
        $concerns = GuidanceFormLatex::escape($concernsRaw !== '' ? $concernsRaw : 'None recorded.');

        // Q2: Seriousness
        $severityRaw = strtolower(trim((string) ($data['concern_severity'] ?? $data['seriousness'] ?? '')));
        $isVerySerious = ($severityRaw === 'very_serious' || $severityRaw === 'very serious');
        $isSerious = ($severityRaw === 'serious');
        $isNotSoSerious = ($severityRaw === 'not_so_serious' || $severityRaw === 'not so serious');
        $checkVerySerious = GuidanceFormLatex::check($isVerySerious);
        $checkSerious = GuidanceFormLatex::check($isSerious);
        $checkNotSoSerious = GuidanceFormLatex::check($isNotSoSerious);

        // Q3-Q8 from F-OGC-GPS-PIF-008-00
        $durationRaw = (string) ($data['problem_duration'] ?? '');
        $duration = GuidanceFormLatex::escape($durationRaw !== '' ? $durationRaw : '---');

        $causeRaw = (string) ($data['perceived_cause'] ?? '');
        $perceivedCause = GuidanceFormLatex::escape($causeRaw !== '' ? $causeRaw : '---');

        $barriersRaw = (string) ($data['coping_barriers'] ?? '');
        $copingBarriers = GuidanceFormLatex::escape($barriersRaw !== '' ? $barriersRaw : '---');

        $triedRaw = (string) ($data['prior_coping_attempts'] ?? '');
        $priorAttempts = GuidanceFormLatex::escape($triedRaw !== '' ? $triedRaw : '---');

        $helpRaw = (string) ($data['desired_help'] ?? '');
        $desiredHelp = GuidanceFormLatex::escape($helpRaw !== '' ? $helpRaw : '---');

        $changesRaw = (string) ($data['hoped_changes'] ?? '');
        $hopedChanges = GuidanceFormLatex::escape($changesRaw !== '' ? $changesRaw : '---');

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verification Code:} ' . GuidanceFormLatex::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = self::renderAttestationBanner($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $attestationStamp = self::renderAttestationStamp($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $metaLine = "\\textbf{Rev:} {$rev} \\quad \\textbf{Effectivity Date:} {$effectivity}"
            . ($instanceNum !== '' ? " \\quad \\textbf{Instance:} {$instanceNum}" : '');
        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            "\\textbf{Form Code:} {$code}",
            $verificationLine,
            'Page \\thepage'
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
\\usepackage[margin=16mm,top=20mm,bottom=20mm,headheight=14pt,headsep=6mm]{geometry}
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

\\begin{mdframed}[backgroundcolor=gray!3]
\\footnotesize
In accordance with the \\textbf{Data Privacy Act of 2012 (RA 10173)}, the University Guidance Center collects and processes your personal information or your son/daughter/ward's personal information and, when necessary, sensitive personal information for the purposes of providing counseling services, conducting assessments or interventions, maintaining records, and coordinating with authorized University officials for student welfare.\\par\\vspace{0.3em}
Processing is based on the University's legitimate educational mandate and/or your consent, particularly when sensitive personal information is involved. The data will be kept confidential and accessed only by authorized personnel. It will be stored securely, retained in accordance with University policies, and disclosed only with your consent or as required by law.\\par\\vspace{0.3em}
You have the right to be informed, access, correct, object to processing, and request the erasure of your personal data or your son/daughter/ward's personal data, subject to applicable legal limitations. For privacy-related concerns, you may contact the University Data Protection Officer (DPO): \\textbf{dpo@foundationu.com}.\\par\\vspace{0.4em}
{$checkConsent} \\textbf{I have read and understood this Privacy Notice and voluntarily give my consent to the processing of my personal or my son/daughter/ward's personal and sensitive personal information for guidance and counseling purposes.}\\\\[0.3em]
\\textbf{Student / Parent / Guardian:} {$name} \\hfill \\textbf{Date:} {$date}
\\end{mdframed}\\par\\vspace{0.6em}

\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Type of Client:} & \\multicolumn{3}{l|}{{$checkWalkIn} Walk-in \\enspace\\quad {$checkFollowUp} Follow-up \\enspace\\quad {$checkReferral} Referral} \\\\ \\hline
\\textbf{Student's Name:} & {$name} & \\textbf{Date and Time:} & {$dateTimeDisplay} \\\\ \\hline
\\textbf{Grade/Strand/Course \\& Year:} & {$course} & \\textbf{Student / MIS ID:} & {$id} \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.7em}

\\noindent\\textbf{1. ISSUES/CONCERNS} \\textit{(How would you describe your current situation? What are you experiencing? What are your main concerns?)}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$concerns}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{2. How serious are these matters for you at this time?}\\quad
{$checkVerySerious} Very Serious \\qquad {$checkSerious} Serious \\qquad {$checkNotSoSerious} Not so Serious\\par\\vspace{0.55em}

\\noindent\\textbf{3. How long have these been your problem?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$duration}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{4. What do you think originally caused these problem/s?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$perceivedCause}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{5. What other things currently making it hard to deal with the problem/s?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$copingBarriers}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{6. What have you already tried in order to deal with the problem/s?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$priorAttempts}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{7. What do you think would help solve the problem/s? What type of help do you want?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$desiredHelp}
\\end{mdframed}\\par\\vspace{0.45em}

\\noindent\\textbf{8. What changes are you hoping for?}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$hopedChanges}
\\end{mdframed}\\par\\vspace{0.8em}

\\noindent\\textbf{Attestation \\& Verification}\\par\\vspace{0.3em}
{$attestationStamp}

\\vfill
\\begin{center}
\\footnotesize\\textit{Department Office: Office of the Guidance Center (OGC) \\quad|\\quad Confidential record protected under RA 10173.}
\\end{center}

\\end{document}
LATEX;
    }

    /**
     * Renders Psychosocial Support Contact Form.
     * Canonical code: F-OGC-GPS-PCF-008-00, rev 00, eff 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     */
    public static function renderPsychosocialContact(array $snapshot, array $options = []): string
    {
        $data = isset($snapshot['data']) && is_array($snapshot['data'])
            ? array_merge($snapshot, $snapshot['data'])
            : $snapshot;

        $instance = (array) ($snapshot['instance'] ?? []);
        $definition = (array) ($snapshot['definition'] ?? []);
        $revision = (array) ($snapshot['revision'] ?? []);

        [$authorAttestation, $cosignerAttestation] = self::resolveAttestations($snapshot, $options);
        $verificationCode = $options['verification_code'] ?? $snapshot['verification_code'] ?? ($snapshot['verification']['verification_code'] ?? null);
        $isDraft = (bool) ($options['is_draft'] ?? $snapshot['is_draft'] ?? (($instance['status'] ?? '') === 'draft'));

        $code = GuidanceFormLatex::escape((string) ($definition['form_code'] ?? 'F-OGC-GPS-PCF-008-00'));
        $title = GuidanceFormLatex::escape((string) ($definition['canonical_title'] ?? 'Psychosocial Support Contact Form'));
        $rev = GuidanceFormLatex::escape((string) ($revision['revision_number'] ?? '00'));

        $effectivityRaw = (string) ($revision['effectivity_date'] ?? 'September 1, 2025');
        if ($effectivityRaw === '2025-09-01' || $effectivityRaw === 'September 1, 2025') {
            $effectivity = 'September 1, 2025 (2025-09-01)';
        } else {
            $effectivity = GuidanceFormLatex::escape($effectivityRaw);
        }

        $instanceNum = GuidanceFormLatex::escape((string) ($instance['instance_number'] ?? $snapshot['instance_number'] ?? $data['instance_number'] ?? ''));

        $dept = GuidanceFormLatex::escape((string) ($data['department'] ?? '---'));
        $sessionDate = GuidanceFormLatex::escape((string) ($data['session_date'] ?? $data['date'] ?? ''));
        $name = GuidanceFormLatex::escape((string) ($data['student_name'] ?? $data['name'] ?? ''));
        $id = GuidanceFormLatex::escape((string) ($data['student_id'] ?? $data['id'] ?? ''));
        $course = GuidanceFormLatex::escape((string) ($data['course_year'] ?? $data['course'] ?? ''));

        $timeStart = GuidanceFormLatex::escape((string) ($data['time_started'] ?? $data['time_start'] ?? ''));
        $timeEnd = GuidanceFormLatex::escape((string) ($data['time_ended'] ?? $data['time_end'] ?? ''));
        $timeStr = ($timeStart !== '' || $timeEnd !== '') ? trim("{$timeStart} -- {$timeEnd}", ' -') : '---';

        $refRaw = strtolower(trim((string) ($data['referral_source'] ?? $data['client_type'] ?? '')));
        $isWalkIn = ($refRaw === '' || str_contains($refRaw, 'walk'));
        $isAssociateInit = str_contains($refRaw, 'associate') || str_contains($refRaw, 'initiated');
        $isReferral = str_contains($refRaw, 'refer');
        $isFollowUpRef = str_contains($refRaw, 'follow');
        $checkRefWalkIn = GuidanceFormLatex::check($isWalkIn);
        $checkRefAssoc = GuidanceFormLatex::check($isAssociateInit);
        $checkRefReferral = GuidanceFormLatex::check($isReferral);
        $checkRefFollowUp = GuidanceFormLatex::check($isFollowUpRef);

        $sessionTypeRaw = strtolower((string) ($data['session_type'] ?? ''));
        $isTypeIntake = str_contains($sessionTypeRaw, 'intake');
        $isTypeFollowUp = str_contains($sessionTypeRaw, 'follow');
        $isTypeCrisis = str_contains($sessionTypeRaw, 'crisis');
        $isTypeGroup = str_contains($sessionTypeRaw, 'group');
        $isTypeIndividual = str_contains($sessionTypeRaw, 'indiv') || (!$isTypeIntake && !$isTypeFollowUp && !$isTypeCrisis && !$isTypeGroup);

        $checkTypeIntake = GuidanceFormLatex::check($isTypeIntake);
        $checkTypeFollowUp = GuidanceFormLatex::check($isTypeFollowUp);
        $checkTypeCrisis = GuidanceFormLatex::check($isTypeCrisis);
        $checkTypeIndiv = GuidanceFormLatex::check($isTypeIndividual);
        $checkTypeGroup = GuidanceFormLatex::check($isTypeGroup);

        $consentChecked = !empty($data['privacy_consent_acknowledged']);
        $checkConsent = GuidanceFormLatex::check($consentChecked);

        $presentingConcerns = GuidanceFormLatex::escape((string) ($data['presenting_concerns'] ?? $data['client_state'] ?? 'None recorded.'));
        $predisposing = GuidanceFormLatex::escape((string) ($data['predisposing_factors'] ?? '---'));
        $precipitating = GuidanceFormLatex::escape((string) ($data['precipitating_factors'] ?? '---'));
        $perpetuating = GuidanceFormLatex::escape((string) ($data['perpetuating_factors'] ?? '---'));
        $protectiveRisk = GuidanceFormLatex::escape((string) ($data['protective_risk_factors'] ?? '---'));
        $interventionPlan = GuidanceFormLatex::escape((string) ($data['intervention_plan'] ?? $data['interventions_used'] ?? 'None recorded.'));
        $followUpPlan = GuidanceFormLatex::escape((string) ($data['follow_up_plan'] ?? $data['action_items'] ?? 'None recorded.'));
        $nextSchedule = GuidanceFormLatex::escape((string) ($data['next_session_schedule'] ?? $data['next_session_date'] ?? $data['next_schedule'] ?? 'As scheduled / on-call'));

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verification Code:} ' . GuidanceFormLatex::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = self::renderAttestationBanner($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $attestationStamp = self::renderAttestationStamp($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $metaLine = "\\textbf{Rev:} {$rev} \\quad \\textbf{Effectivity Date:} {$effectivity}"
            . ($instanceNum !== '' ? " \\quad \\textbf{Instance:} {$instanceNum}" : '');
        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            "\\textbf{Form Code:} {$code}",
            $verificationLine,
            'Page \\thepage'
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
\\usepackage[margin=16mm,top=20mm,bottom=20mm,headheight=14pt,headsep=6mm]{geometry}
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

\\begin{mdframed}[backgroundcolor=gray!3]
\\footnotesize
\\textbf{PRIVACY NOTICE AND CONSENT:} In accordance with the \\textbf{Data Privacy Act of 2012 (RA 10173)}, the University Guidance Center collects and processes your personal information or your son/daughter/ward's personal information and, when necessary, sensitive personal information for the purposes of providing counseling services, conducting assessments or interventions, maintaining records, and coordinating with authorized University officials for student welfare.\\par\\vspace{0.25em}
Processing is based on the University's legitimate educational mandate and/or your consent, particularly when sensitive personal information is involved. The data will be kept confidential and accessed only by authorized personnel. It will be stored securely, retained in accordance with University policies, and disclosed only with your consent or as required by law.\\par\\vspace{0.25em}
You have the right to be informed, access, correct, object to processing, and request the erasure of your personal data or your son/daughter/ward's personal data, subject to applicable legal limitations. For privacy-related concerns, you may contact the University Data Protection Officer (DPO): \\textbf{dpo@foundationu.com}.\\par\\vspace{0.35em}
{$checkConsent} \\textbf{I have read and understood this Privacy Notice and voluntarily give my consent to the processing of my personal or my son/daughter/ward's personal and sensitive personal information for guidance and counseling purposes.}\\\\[0.25em]
\\textbf{Student / Parent / Guardian:} {$name} \\hfill \\textbf{Date:} {$sessionDate}
\\end{mdframed}\\par\\vspace{0.6em}

\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Department:} & {$dept} & \\textbf{Date:} & {$sessionDate} \\\\ \\hline
\\textbf{Name of Student:} & {$name} & \\textbf{Student / MIS ID:} & {$id} \\\\ \\hline
\\textbf{Course / Year / Grade / Section:} & {$course} & \\textbf{Time Started / Ended:} & {$timeStr} \\\\ \\hline
\\textbf{Contact Source:} & \\multicolumn{3}{l|}{{$checkRefWalkIn} Walk in \\enspace {$checkRefAssoc} Counselor Associate-initiated \\enspace {$checkRefReferral} Referral \\enspace {$checkRefFollowUp} Follow-up} \\\\ \\hline
\\textbf{Type of Session:} & \\multicolumn{3}{l|}{{$checkTypeIntake} Intake \\enspace {$checkTypeFollowUp} Follow-up \\enspace {$checkTypeCrisis} Crisis \\enspace {$checkTypeIndiv} Individual \\enspace {$checkTypeGroup} Group} \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.7em}

\\noindent\\textbf{Summary of Psychosocial Support Session}\\par\\vspace{0.35em}
\\noindent\\textbf{Presenting Concern/s:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$presentingConcerns}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Predisposing Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$predisposing}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Precipitating Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$precipitating}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Perpetuating Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$perpetuating}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Protective / Risk Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$protectiveRisk}
\\end{mdframed}\\par\\vspace{0.6em}

\\noindent\\textbf{Plans:}\\par\\vspace{0.35em}
\\noindent\\textbf{Intervention:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$interventionPlan}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Follow up:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$followUpPlan}
\\end{mdframed}\\par\\vspace{0.5em}

\\noindent\\textbf{Next Session / Follow-Up}\\\\[0.2em]
\\noindent\\textbf{Schedule for Next Session (Date and Time):} {$nextSchedule}\\par\\vspace{0.8em}

\\noindent\\textbf{Counselor Associate's Signature / Attestation}\\par\\vspace{0.3em}
{$attestationStamp}

\\vfill
\\begin{center}
\\footnotesize\\textit{Department Office: Office of the Guidance Center (OGC) \\quad|\\quad Confidential record protected under RA 10173.}
\\end{center}

\\end{document}
LATEX;
    }

    /**
     * Renders Counseling Contact Sheet (alternate: Counseling Contact Form).
     * Canonical code: F-OGC-GCS-CCF-009-00, rev 00, eff 2025-09-01.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     */
    public static function renderCounselingContact(array $snapshot, array $options = []): string
    {
        $data = isset($snapshot['data']) && is_array($snapshot['data'])
            ? array_merge($snapshot, $snapshot['data'])
            : $snapshot;

        $instance = (array) ($snapshot['instance'] ?? []);
        $definition = (array) ($snapshot['definition'] ?? []);
        $revision = (array) ($snapshot['revision'] ?? []);

        [$authorAttestation, $cosignerAttestation] = self::resolveAttestations($snapshot, $options);
        $verificationCode = $options['verification_code'] ?? $snapshot['verification_code'] ?? ($snapshot['verification']['verification_code'] ?? null);
        $isDraft = (bool) ($options['is_draft'] ?? $snapshot['is_draft'] ?? (($instance['status'] ?? '') === 'draft'));

        $code = GuidanceFormLatex::escape((string) ($definition['form_code'] ?? 'F-OGC-GCS-CCF-009-00'));
        $title = GuidanceFormLatex::escape((string) ($definition['canonical_title'] ?? 'Counseling Contact Sheet'));
        $rev = GuidanceFormLatex::escape((string) ($revision['revision_number'] ?? '00'));

        $effectivityRaw = (string) ($revision['effectivity_date'] ?? 'September 1, 2025');
        if ($effectivityRaw === '2025-09-01' || $effectivityRaw === 'September 1, 2025') {
            $effectivity = 'September 1, 2025 (2025-09-01)';
        } else {
            $effectivity = GuidanceFormLatex::escape($effectivityRaw);
        }

        $instanceNum = GuidanceFormLatex::escape((string) ($instance['instance_number'] ?? $snapshot['instance_number'] ?? $data['instance_number'] ?? ''));

        $dept = GuidanceFormLatex::escape((string) ($data['department'] ?? '---'));
        $sessionDate = GuidanceFormLatex::escape((string) ($data['session_date'] ?? $data['date'] ?? ''));
        $name = GuidanceFormLatex::escape((string) ($data['student_name'] ?? $data['name'] ?? ''));
        $id = GuidanceFormLatex::escape((string) ($data['student_id'] ?? $data['id'] ?? ''));
        $course = GuidanceFormLatex::escape((string) ($data['course_year'] ?? $data['course'] ?? ''));

        $timeStart = GuidanceFormLatex::escape((string) ($data['time_started'] ?? $data['time_start'] ?? ''));
        $timeEnd = GuidanceFormLatex::escape((string) ($data['time_ended'] ?? $data['time_end'] ?? ''));
        $timeStr = ($timeStart !== '' || $timeEnd !== '') ? trim("{$timeStart} -- {$timeEnd}", ' -') : '---';

        $refRaw = strtolower(trim((string) ($data['referral_source'] ?? $data['client_type'] ?? '')));
        $isWalkIn = ($refRaw === '' || str_contains($refRaw, 'walk'));
        $isCounselorInit = str_contains($refRaw, 'counselor') || str_contains($refRaw, 'initiated');
        $isReferral = str_contains($refRaw, 'refer');
        $isFollowUpRef = str_contains($refRaw, 'follow');
        $checkRefWalkIn = GuidanceFormLatex::check($isWalkIn);
        $checkRefCounselor = GuidanceFormLatex::check($isCounselorInit);
        $checkRefReferral = GuidanceFormLatex::check($isReferral);
        $checkRefFollowUp = GuidanceFormLatex::check($isFollowUpRef);

        $sessionTypeRaw = strtolower((string) ($data['session_type'] ?? ''));
        $isTypeIntake = str_contains($sessionTypeRaw, 'intake');
        $isTypeFollowUp = str_contains($sessionTypeRaw, 'follow');
        $isTypeCrisis = str_contains($sessionTypeRaw, 'crisis');
        $isTypeGroup = str_contains($sessionTypeRaw, 'group');
        $isTypeIndividual = str_contains($sessionTypeRaw, 'indiv') || (!$isTypeIntake && !$isTypeFollowUp && !$isTypeCrisis && !$isTypeGroup);

        $checkTypeIntake = GuidanceFormLatex::check($isTypeIntake);
        $checkTypeFollowUp = GuidanceFormLatex::check($isTypeFollowUp);
        $checkTypeCrisis = GuidanceFormLatex::check($isTypeCrisis);
        $checkTypeIndiv = GuidanceFormLatex::check($isTypeIndividual);
        $checkTypeGroup = GuidanceFormLatex::check($isTypeGroup);

        $consentChecked = !empty($data['privacy_consent_acknowledged']);
        $checkConsent = GuidanceFormLatex::check($consentChecked);

        $presentingConcerns = GuidanceFormLatex::escape((string) ($data['presenting_concerns'] ?? $data['concerns_discussed'] ?? $data['concerns'] ?? 'None recorded.'));
        $predisposing = GuidanceFormLatex::escape((string) ($data['predisposing_factors'] ?? '---'));
        $precipitating = GuidanceFormLatex::escape((string) ($data['precipitating_factors'] ?? '---'));
        $perpetuating = GuidanceFormLatex::escape((string) ($data['perpetuating_factors'] ?? '---'));
        $protectiveRisk = GuidanceFormLatex::escape((string) ($data['protective_risk_factors'] ?? '---'));
        $interventionPlan = GuidanceFormLatex::escape((string) ($data['intervention_plan'] ?? $data['interventions_and_responses'] ?? $data['interventions'] ?? 'None recorded.'));
        $followUpPlan = GuidanceFormLatex::escape((string) ($data['follow_up_plan'] ?? $data['homework_and_commitments'] ?? $data['homework'] ?? '---'));
        $nextSchedule = GuidanceFormLatex::escape((string) ($data['next_session_schedule'] ?? $data['next_schedule'] ?? $data['next_session_date'] ?? 'As scheduled / on-call'));

        $watermark = $isDraft
            ? "\\usepackage{draftwatermark}\n\\SetWatermarkText{DRAFT - PREVIEW ONLY}\n\\SetWatermarkScale{0.6}\n\\SetWatermarkColor[gray]{0.85}\n"
            : '';

        $verificationLine = $verificationCode !== null && $verificationCode !== ''
            ? '\\textbf{Verification Code:} ' . GuidanceFormLatex::escape($verificationCode) . ' \\quad \\textit{(Verify status at authorized Synapse portal)}'
            : '\\textbf{Status:} Provisional Draft';

        $attestationBanner = self::renderAttestationBanner($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $attestationStamp = self::renderAttestationStamp($authorAttestation, $cosignerAttestation, $verificationCode, $isDraft);
        $metaLine = "\\textbf{Rev:} {$rev} \\quad \\textbf{Effectivity Date:} {$effectivity}"
            . ($instanceNum !== '' ? " \\quad \\textbf{Instance:} {$instanceNum}" : '');
        $headerColors = DocumentHeaderLatex::colorDefinitions();
        $fancy = DocumentHeaderLatex::fancyHeaderFooter(
            'Office of the Guidance Center',
            "\\textbf{Form Code:} {$code}",
            $verificationLine,
            'Page \\thepage'
        );
        $headerContainer = DocumentHeaderLatex::headerContainer(
            'guidance',
            'OFFICE OF THE GUIDANCE CENTER',
            $title,
            $metaLine,
            '{\\footnotesize\\textit{(Counseling Contact Form)}}'
        );

        return <<<LATEX
\\documentclass[10pt,a4paper]{article}
\\pdfminorversion=4
\\usepackage[margin=16mm,top=20mm,bottom=20mm,headheight=14pt,headsep=6mm]{geometry}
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

\\begin{mdframed}[backgroundcolor=gray!3]
\\footnotesize
\\textbf{PRIVACY NOTICE AND CONSENT:} In accordance with the \\textbf{Data Privacy Act of 2012 (RA 10173)}, the University Guidance Center collects and processes your personal information or your son/daughter/ward's personal information and, when necessary, sensitive personal information for the purposes of providing counseling services, conducting assessments or interventions, maintaining records, and coordinating with authorized University officials for student welfare.\\par\\vspace{0.25em}
Processing is based on the University's legitimate educational mandate and/or your consent, particularly when sensitive personal information is involved. The data will be kept confidential and accessed only by authorized personnel. It will be stored securely, retained in accordance with University policies, and disclosed only with your consent or as required by law.\\par\\vspace{0.25em}
You have the right to be informed, access, correct, object to processing, and request the erasure of your personal data or your son/daughter/ward's personal data, subject to applicable legal limitations. For privacy-related concerns, you may contact the University Data Protection Officer (DPO): \\textbf{dpo@foundationu.com}.\\par\\vspace{0.35em}
{$checkConsent} \\textbf{I have read and understood this Privacy Notice and voluntarily give my consent to the processing of my personal or my son/daughter/ward's personal and sensitive personal information for guidance and counseling purposes.}\\\\[0.25em]
\\textbf{Student / Parent / Guardian:} {$name} \\hfill \\textbf{Date:} {$sessionDate}
\\end{mdframed}\\par\\vspace{0.6em}

\\begin{tabularx}{\\textwidth}{|l|X|l|X|}
\\hline
\\textbf{Department:} & {$dept} & \\textbf{Date:} & {$sessionDate} \\\\ \\hline
\\textbf{Name of Student:} & {$name} & \\textbf{Student / MIS ID:} & {$id} \\\\ \\hline
\\textbf{Course / Year / Grade / Section:} & {$course} & \\textbf{Time Started / Ended:} & {$timeStr} \\\\ \\hline
\\textbf{Contact Source:} & \\multicolumn{3}{l|}{{$checkRefWalkIn} Walk in \\enspace {$checkRefCounselor} Counselor-initiated \\enspace {$checkRefReferral} Referral \\enspace {$checkRefFollowUp} Follow-up} \\\\ \\hline
\\textbf{Type of Session:} & \\multicolumn{3}{l|}{{$checkTypeIntake} Intake \\enspace {$checkTypeFollowUp} Follow-up \\enspace {$checkTypeCrisis} Crisis \\enspace {$checkTypeIndiv} Individual \\enspace {$checkTypeGroup} Group} \\\\ \\hline
\\end{tabularx}\\par\\vspace{0.7em}

\\noindent\\textbf{Summary of Counseling Session}\\par\\vspace{0.35em}
\\noindent\\textbf{Presenting Concern/s:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$presentingConcerns}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Predisposing Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$predisposing}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Precipitating Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$precipitating}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Perpetuating Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$perpetuating}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Protective / Risk Factors:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$protectiveRisk}
\\end{mdframed}\\par\\vspace{0.6em}

\\noindent\\textbf{Plans:}\\par\\vspace{0.35em}
\\noindent\\textbf{Intervention:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$interventionPlan}
\\end{mdframed}\\par\\vspace{0.4em}

\\noindent\\textbf{Follow up:}\\par
\\begin{mdframed}[backgroundcolor=gray!2]
{$followUpPlan}
\\end{mdframed}\\par\\vspace{0.5em}

\\noindent\\textbf{Next Session / Follow-Up}\\\\[0.2em]
\\noindent\\textbf{Schedule for Next Session (Date and Time):} {$nextSchedule}\\par\\vspace{0.8em}

\\noindent\\textbf{Counselor's Signature / Attestation}\\par\\vspace{0.3em}
{$attestationStamp}

\\vfill
\\begin{center}
\\footnotesize\\textit{Department Office: Office of the Guidance Center (OGC) \\quad|\\quad Confidential record protected under RA 10173.}
\\end{center}

\\end{document}
LATEX;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $options
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private static function resolveAttestations(array $snapshot, array $options): array
    {
        $author = $options['attestation'] ?? $snapshot['attestation'] ?? null;
        $cosigner = $options['cosigner_attestation']
            ?? $options['co_signer']
            ?? $options['cosigner']
            ?? $options['supervisor_attestation']
            ?? $snapshot['cosigner_attestation']
            ?? $snapshot['co_signer']
            ?? $snapshot['cosigner']
            ?? $snapshot['supervisor_attestation']
            ?? null;

        $all = $options['attestations'] ?? $snapshot['attestations'] ?? null;
        if (is_array($all) && !empty($all)) {
            foreach ($all as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $role = strtolower((string) ($item['signer_role'] ?? ''));
                if (str_contains($role, 'cosign') || str_contains($role, 'supervisor')) {
                    $cosigner ??= $item;
                } else {
                    $author ??= $item;
                }
            }
        }

        if (is_array($author)) {
            if (isset($author['author']) && is_array($author['author'])) {
                if (isset($author['cosigner']) && is_array($author['cosigner'])) {
                    $cosigner ??= $author['cosigner'];
                }
                $author = $author['author'];
            }
            if ($cosigner === null && isset($author['cosigner']) && is_array($author['cosigner'])) {
                $cosigner = $author['cosigner'];
            }
            if ($cosigner === null && (!empty($author['cosigner_name']) || !empty($author['supervisor_name']))) {
                $cosigner = [
                    'signer_name' => $author['cosigner_name'] ?? $author['supervisor_name'],
                    'signer_role' => $author['cosigner_role'] ?? $author['supervisor_role'] ?? 'Guidance Supervisor',
                    'attested_at' => $author['cosigned_at'] ?? $author['supervisor_attested_at'] ?? $author['attested_at'] ?? '',
                    'snapshot_hash' => $author['cosigner_snapshot_hash'] ?? $author['snapshot_hash'] ?? '',
                ];
            }
            if ($cosigner === null && strtolower((string) ($author['signer_role'] ?? '')) === 'cosigner') {
                $cosigner = $author;
            }
        }

        return [$author, $cosigner];
    }

    private static function renderAttestationBanner(
        ?array $author,
        ?array $cosigner,
        ?string $verificationCode,
        bool $isDraft
    ): string {
        if ($isDraft) {
            return "\\begin{mdframed}[backgroundcolor=orange!10]\n"
                . "\\small \\textbf{ATTENTION:} Unfinalized draft record. Not official without authenticated attestation.\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        }

        if ($author === null && $cosigner === null) {
            return "\\begin{mdframed}[backgroundcolor=gray!5]\n"
                . "\\small \\textbf{Status:} Provisional Record (Awaiting Attestation)\n"
                . "\\end{mdframed}\\par\\vspace{0.8em}\n";
        }

        $lines = [];
        if ($author !== null) {
            $name = GuidanceFormLatex::escape((string) ($author['signer_name'] ?? $author['name'] ?? $author['signer_role'] ?? 'Counselor'));
            $role = GuidanceFormLatex::escape((string) ($author['signer_role'] ?? 'Counselor'));
            $date = GuidanceFormLatex::escape((string) ($author['attested_at'] ?? $author['date'] ?? ''));
            $hash = GuidanceFormLatex::escape(substr((string) ($author['snapshot_hash'] ?? ''), 0, 16) . '...');
            $lines[] = "\\textbf{Digitally Finalized by:} {$name} ({$role}) on {$date}";
            $lines[] = "\\textbf{Record Hash (SHA-256):} \\texttt{{$hash}} \\quad \\textbf{Method:} Authenticated Account Attestation";
        }

        if ($cosigner !== null) {
            $cosignerName = GuidanceFormLatex::escape((string) ($cosigner['signer_name'] ?? $cosigner['name'] ?? $cosigner['supervisor_name'] ?? $cosigner['signer_role'] ?? 'Supervisor'));
            $cosignerDate = GuidanceFormLatex::escape((string) ($cosigner['attested_at'] ?? $cosigner['cosigned_at'] ?? $cosigner['date'] ?? ''));
            $lines[] = "\\textbf{Supervisor Co-Signature:} Digitally co-signed by {$cosignerName} on {$cosignerDate}";
        }

        if ($verificationCode !== null && $verificationCode !== '') {
            $lines[] = "\\textbf{Verification Code:} " . GuidanceFormLatex::escape($verificationCode);
        }

        return "\\begin{mdframed}[backgroundcolor=gray!10]\n\\small\n"
            . implode(" \\\\\n", $lines) . "\n"
            . "\\end{mdframed}\\par\\vspace{0.8em}\n";
    }

    private static function renderAttestationStamp(
        ?array $author,
        ?array $cosigner,
        ?string $verificationCode,
        bool $isDraft
    ): string {
        if ($isDraft) {
            return <<<LATEX
\\noindent\\begin{mdframed}[backgroundcolor=orange!5]
\\small\\textbf{Draft Watermark Notice:} This is an unfinalized preview document. Digital attestations and verification hashes are applied upon formal review and electronic signing.
\\end{mdframed}
LATEX;
        }

        $authorName = $author !== null ? GuidanceFormLatex::escape((string) ($author['signer_name'] ?? $author['name'] ?? 'Counselor')) : '---';
        $authorRole = $author !== null ? GuidanceFormLatex::escape((string) ($author['signer_role'] ?? 'Counselor')) : '---';
        $authorDate = $author !== null ? GuidanceFormLatex::escape((string) ($author['attested_at'] ?? '')) : '---';
        $vCode = $verificationCode !== null && $verificationCode !== '' ? GuidanceFormLatex::escape($verificationCode) : 'SYN-VERIFIED';

        if ($cosigner !== null) {
            $cosName = GuidanceFormLatex::escape((string) ($cosigner['signer_name'] ?? $cosigner['name'] ?? $cosigner['supervisor_name'] ?? 'Supervisor'));
            $cosRole = GuidanceFormLatex::escape((string) ($cosigner['signer_role'] ?? 'Guidance Supervisor'));
            $cosDate = GuidanceFormLatex::escape((string) ($cosigner['attested_at'] ?? $cosigner['cosigned_at'] ?? ''));

            return <<<LATEX
\\noindent\\begin{tabularx}{\\textwidth}{|X|X|}
\\hline
\\textbf{Author Attestation} & \\textbf{Supervisor Co-Signature} \\\\ \\hline
\\footnotesize\\textbf{Digitally attested by:} {$authorName} & \\footnotesize Digitally co-signed by {$cosName} on {$cosDate} \\\\
\\footnotesize\\textbf{Designation:} {$authorRole} & \\footnotesize\\textbf{Supervisory Role:} {$cosRole} \\\\
\\footnotesize\\textbf{Attested At:} {$authorDate} & \\footnotesize\\textbf{Co-signed At:} {$cosDate} \\\\
\\footnotesize\\textbf{Attestation Method:} Authenticated Account & \\footnotesize\\textbf{Verification Code:} {$vCode} \\\\ \\hline
\\end{tabularx}
LATEX;
        }

        return <<<LATEX
\\noindent\\begin{tabularx}{\\textwidth}{|X|X|}
\\hline
\\textbf{Author Attestation} & \\textbf{Supervisory Standing / Verification} \\\\ \\hline
\\footnotesize\\textbf{Digitally attested by:} {$authorName} & \\footnotesize\\textbf{Direct Finalization Eligibility:} Verified \\\\
\\footnotesize\\textbf{Designation:} {$authorRole} & \\footnotesize\\textbf{Professional Standing:} Licensed Guidance Counselor \\\\
\\footnotesize\\textbf{Attested At:} {$authorDate} & \\footnotesize\\textbf{Verification Code:} {$vCode} \\\\ \\hline
\\end{tabularx}
LATEX;
    }
}
