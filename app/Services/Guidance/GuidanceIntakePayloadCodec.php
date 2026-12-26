<?php

declare(strict_types=1);

namespace App\Services\Guidance;

use App\Services\Crypto\EncryptionService;
use App\Services\Logging\SafeExceptionLogger;
use Throwable;

/**
 * Owns the Guidance General Referral Concern Catalog and AES-256-GCM payload decryption
 * for intake referrals (extracted from GuidanceIntakeService).
 */
final class GuidanceIntakePayloadCodec
{
    public const CATALOG_VERSION = GuidanceIntakeService::CATALOG_VERSION;
    public const FORM_CODE = GuidanceIntakeService::FORM_CODE;

    public function __construct(private EncryptionService $encryptionService)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public static function concernCatalog(): array
    {
        return [
            'version'   => self::CATALOG_VERSION,
            'form_code' => self::FORM_CODE,
            'title'     => 'Guidance General Referral Concern Catalog',
            'checklist' => [
                'family_concerns'            => 'Family concerns',
                'poor_self_esteem'           => 'Poor Self-esteem',
                'victim_of_bullying'         => 'Victim of bullying',
                'victim_of_physical_abuse'   => 'Victim of physical abuse',
                'victim_of_sexual_abuse'     => 'Victim of sexual abuse',
                'anger_management_issues'    => 'Anger management issues',
                'out_of_touch_with_reality'  => 'Student seemed out of touch with reality (e.g., having bizarre thoughts or perceptions)',
                'excessive_fear'             => 'Excessive fear',
                'excessive_anxiety'          => 'Excessive anxiety',
                'persistent_sadness'         => 'Persistent sadness',
                'self_harming_tendencies'    => 'Self-harming tendencies/behaviors',
                'absenteeism'                => 'Absenteeism',
                'tardiness'                  => 'Tardiness',
                'inattentiveness'            => 'Inattentiveness',
                'disruptive_behaviors'       => 'Disruptive behaviors inside the classroom',
                'bullying'                   => 'Bullying',
                'fighting'                   => 'Fighting',
                'stealing'                   => 'Stealing',
                'cheating'                   => 'Cheating',
                'extreme_behavioral_changes' => 'Extreme behavioral changes',
                'others'                     => 'Others (Please specify)',
            ],
            'items' => [
                ['code' => 'family_concerns', 'label' => 'Family concerns', 'description' => 'Observed family or home-related difficulties affecting the student'],
                ['code' => 'poor_self_esteem', 'label' => 'Poor Self-esteem', 'description' => 'Persistent self-doubt, low confidence, or negative self-regard'],
                ['code' => 'victim_of_bullying', 'label' => 'Victim of bullying', 'description' => 'Student experiencing verbal, physical, social, or cyber bullying'],
                ['code' => 'victim_of_physical_abuse', 'label' => 'Victim of physical abuse', 'description' => 'Suspected or reported physical mistreatment or harm'],
                ['code' => 'victim_of_sexual_abuse', 'label' => 'Victim of sexual abuse', 'description' => 'Suspected or reported sexual abuse or exploitation'],
                ['code' => 'anger_management_issues', 'label' => 'Anger management issues', 'description' => 'Frequent outbursts, difficulty regulating frustration or anger'],
                ['code' => 'out_of_touch_with_reality', 'label' => 'Student seemed out of touch with reality (e.g., having bizarre thoughts or perceptions)', 'description' => 'Unusual beliefs, disorganized speech, or disorientation'],
                ['code' => 'excessive_fear', 'label' => 'Excessive fear', 'description' => 'Intense or persistent fearfulness interfering with school functioning'],
                ['code' => 'excessive_anxiety', 'label' => 'Excessive anxiety', 'description' => 'Marked nervousness, panic, or worry in class or school activities'],
                ['code' => 'persistent_sadness', 'label' => 'Persistent sadness', 'description' => 'Ongoing tearfulness, low mood, or emotional withdrawal'],
                ['code' => 'self_harming_tendencies', 'label' => 'Self-harming tendencies/behaviors', 'description' => 'Statements, indicators, or acts of self-injury or hopelessness'],
                ['code' => 'absenteeism', 'label' => 'Absenteeism', 'description' => 'Repeated or unexcused absences from classes'],
                ['code' => 'tardiness', 'label' => 'Tardiness', 'description' => 'Frequent late arrival to classes or school activities'],
                ['code' => 'inattentiveness', 'label' => 'Inattentiveness', 'description' => 'Persistent difficulty sustaining attention or focus in class'],
                ['code' => 'disruptive_behaviors', 'label' => 'Disruptive behaviors inside the classroom', 'description' => 'Behaviors that repeatedly interrupt teaching or classroom order'],
                ['code' => 'bullying', 'label' => 'Bullying', 'description' => 'Intimidation, harassment, or aggression toward peers'],
                ['code' => 'fighting', 'label' => 'Fighting', 'description' => 'Physical altercations or violent confrontations with others'],
                ['code' => 'stealing', 'label' => 'Stealing', 'description' => 'Taking belongings or property belonging to others'],
                ['code' => 'cheating', 'label' => 'Cheating', 'description' => 'Academic dishonesty on tests, outputs, or school requirements'],
                ['code' => 'extreme_behavioral_changes', 'label' => 'Extreme behavioral changes', 'description' => 'Sudden or pronounced shifts in demeanor, habits, or conduct'],
                ['code' => 'others', 'label' => 'Others (Please specify)', 'description' => 'Other observable reasons specified by the referring personnel'],
            ],
        ];
    }

    /**
     * Decrypts encrypted selections, narrative, and prior actions on an intake referral row.
     *
     * @param array<string, mixed> $referral
     * @return array<string, mixed>
     */
    public function decryptPayload(array $referral): array
    {
        $decrypted = $referral;

        $aadTenant = (int) ($referral['branch_id'] ?? \App\Services\CurrentBranch::id());
        $aadSubject = isset($referral['subject_person_id']) && (int) $referral['subject_person_id'] > 0
            ? (int) $referral['subject_person_id']
            : (isset($referral['patient_person_id']) && (int) $referral['patient_person_id'] > 0 ? (int) $referral['patient_person_id'] : null);

        $decryptionFailed = false;
        if (! empty($referral['selections_cipher'])
            && ! empty($referral['selections_nonce'])
            && ! empty($referral['selections_tag'])) {
            try {
                $rawSelections = $this->encryptionService->decryptWithLegacyFallback(
                    $referral['selections_cipher'],
                    $referral['selections_nonce'],
                    $referral['selections_tag'],
                    (int) ($referral['selections_key_version'] ?? 1),
                    EncryptionService::contextAad($aadTenant, 'referrals', 'selections', $aadSubject)
                );
                $decrypted['selections'] = json_decode($rawSelections, true) ?? [];
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'guidance.intake.decrypt_selections', [
                    'referral_id' => (int) ($referral['id'] ?? 0),
                ], 'error');
                $decrypted['selections'] = [];
                $decryptionFailed = true;
            }
        } else {
            $decrypted['selections'] = [];
        }

        if (! empty($referral['narrative_cipher'])
            && ! empty($referral['narrative_nonce'])
            && ! empty($referral['narrative_tag'])) {
            try {
                $decrypted['narrative'] = $this->encryptionService->decryptWithLegacyFallback(
                    $referral['narrative_cipher'],
                    $referral['narrative_nonce'],
                    $referral['narrative_tag'],
                    (int) ($referral['narrative_key_version'] ?? 1),
                    EncryptionService::contextAad($aadTenant, 'referrals', 'narrative', $aadSubject)
                );
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'guidance.intake.decrypt_narrative', [
                    'referral_id' => (int) ($referral['id'] ?? 0),
                ], 'error');
                $decrypted['narrative'] = '';
                $decryptionFailed = true;
            }
        } else {
            $decrypted['narrative'] = '';
        }

        if (! empty($referral['prior_actions_cipher'])
            && ! empty($referral['prior_actions_nonce'])
            && ! empty($referral['prior_actions_tag'])) {
            try {
                $decrypted['prior_actions'] = $this->encryptionService->decryptWithLegacyFallback(
                    $referral['prior_actions_cipher'],
                    $referral['prior_actions_nonce'],
                    $referral['prior_actions_tag'],
                    (int) ($referral['prior_actions_key_version'] ?? 1),
                    EncryptionService::contextAad($aadTenant, 'referrals', 'prior_actions', $aadSubject)
                );
            } catch (Throwable $e) {
                SafeExceptionLogger::log($e, 'guidance.intake.decrypt_prior_actions', [
                    'referral_id' => (int) ($referral['id'] ?? 0),
                ], 'error');
                $decrypted['prior_actions'] = null;
                $decryptionFailed = true;
            }
        } else {
            $decrypted['prior_actions'] = null;
        }
        $decrypted['decryption_failed'] = $decryptionFailed;

        unset(
            $decrypted['selections_cipher'],
            $decrypted['selections_nonce'],
            $decrypted['selections_tag'],
            $decrypted['selections_key_version'],
            $decrypted['narrative_cipher'],
            $decrypted['narrative_nonce'],
            $decrypted['narrative_tag'],
            $decrypted['narrative_key_version'],
            $decrypted['prior_actions_cipher'],
            $decrypted['prior_actions_nonce'],
            $decrypted['prior_actions_tag'],
            $decrypted['prior_actions_key_version']
        );

        return $decrypted;
    }
}
