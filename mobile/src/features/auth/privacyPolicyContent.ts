export interface PrivacyPolicySubsection {
  subheading: string;
  intro?: string;
  items?: string[];
  outro?: string;
}

export interface PrivacyPolicySection {
  heading: string;
  paragraphs?: string[];
  list?: string[];
  trailingParagraphs?: string[];
  subsections?: PrivacyPolicySubsection[];
}

export const PRIVACY_POLICY_TITLE = 'Foundation University — Data Privacy Policy';

export const PRIVACY_CONSENT_ERROR =
  'Please confirm that you have read and agree to the Foundation University Data Privacy Policy before signing in.';

export const PRIVACY_POLICY_SECTIONS: PrivacyPolicySection[] = [
  {
    heading: 'I. INTRODUCTION',
    paragraphs: [
      'This Data Privacy Policy is established by Foundation University in accordance with the Data Privacy Act of 2012, which aims to safeguard the fundamental human right of every individual to privacy while ensuring the free flow of information for innovation, growth, and national development.',
      'The Data Privacy Act of 2012 defines personal information as any information, whether recorded in material form or not, from which the identity of an individual is apparent or can be reasonably and directly ascertained by the entity holding the information, or which, when combined with other information, would directly and certainly identify an individual.',
      'Sensitive personal information refers to personal information:',
    ],
    list: [
      '1. About an individual’s race, ethnic origin, marital status, age, color, and religious, philosophical, or political affiliations;',
      '2. About an individual’s health, education, genetic or sexual life, or any proceeding for an offense committed or alleged to have been committed by such individual, the disposition of such proceedings, or the sentence of any court in such proceedings;',
      '3. Issued by government agencies that are specific to an individual, including but not limited to social security numbers, past or current health records, licenses or their denial, suspension or revocation, and tax returns; and',
      '4. Specifically classified as such by an executive order or an act of Congress.',
    ],
    trailingParagraphs: [
      'Privileged information refers to any and all forms of data that, under the Rules of Court and other pertinent laws, constitute privileged communication.',
      'Personal data refers collectively to personal information, sensitive personal information, and privileged information, whether stored in an information and communications system, a relevant filing system, or intended to form part of such systems.',
      'Data subject refers to an individual whose personal information is processed.',
      'The University is a higher educational institution committed to respecting the privacy rights of its community and to protecting information collected from each individual, in accordance with the Data Privacy Act.',
    ],
  },
  {
    heading: 'II. COVERAGE',
    paragraphs: [
      'This Privacy Policy shall apply to all departments, colleges, and offices of the University, including all units that collect, store, or process personal data in the performance of their functions and services.',
    ],
  },
  {
    heading: 'III. PURPOSE OF PROCESSING PERSONAL DATA',
    paragraphs: [
      'The University uses students’ personal data to pursue its legitimate interests as an educational institution. This includes a range of academic, administrative, research, historical, safety, and statistical purposes, to the extent permitted or required by law. Personal data may be used for purposes such as:',
    ],
    list: [
      'a. Enrolment and admissions;',
      'b. Processing of grades;',
      'c. Maintaining transcripts of records;',
      'd. Processing permits for student activities on and off campus;',
      'e. Capturing entry and exit logs using biometrics, turnstiles, or any other technology at designated university access points;',
      'f. Gathering data for statistical and research purposes;',
      'g. Processing scholarship grants for qualified students;',
      'h. Publication in official university platforms (e.g., digital magazines, student publications, university website, social media, public advisories, yearbooks);',
      'i. Managing alumni records;',
      'j. Coordinating with law enforcement agencies regarding security and safety concerns;',
      'k. Coordinating with private and public health institutions;',
      'l. Sharing graduates’ information with prospective employers.',
    ],
  },
  {
    heading: 'IV. PROCESSING OF PERSONAL DATA',
    paragraphs: [
      'The University gathers, generates, receives, and uses personal data in various forms. These include photographs, videos, sound recordings, electronically transmitted data, and written records. The nature of this information may vary depending on how it is collected, its type, intended purpose, and the duration for which it is needed.',
    ],
    subsections: [
      {
        subheading: 'a. Admission Process',
        intro: 'Personal data collected during the admission process include, but are not limited to, the following:',
        items: [
          'Name, Age, Citizenship, Residence, Date of Birth, Place of Birth, Religious Affiliation, Phone Number, Email Address, Previous School Records, and Medical Records.',
        ],
        outro: 'This information is gathered either through the online enrollment system or by submitting a completed enrollment form to the Registrar’s Office.',
      },
      {
        subheading: 'b. Student Residency Period',
        intro: 'While enrolled at Foundation University, personal data may be collected through various departments and offices. This includes, but is not limited to:',
        items: [
          'Academic records and performance (e.g., attendance, grades)',
          'CCTV recordings and photographs taken within campus premises',
          'Entry and exit logs captured using biometrics, turnstiles, or any other technology at designated university access points',
          'Membership in student organizations and disciplinary records or involvement in incidents',
          'Participation in university-sanctioned co-curricular activities, seminars, workshops, and outreach activities',
        ],
      },
      {
        subheading: 'c. Third-Party Information',
        intro: 'Personal information released to the University by third parties may be used for educational purposes, student welfare, and other legitimate interests of the University. Non-essential information shall be properly disposed of to ensure the protection of the student’s privacy.',
      },
    ],
  },
  {
    heading: 'V. STORAGE',
    paragraphs: [
      'Personal Data is stored in a variety of databases, media, and formats. While the University is actively digitizing its records through the Management Information System, many units and offices still maintain paper-based records. Units and offices that may retain personal data include:',
    ],
    list: [
      '• Management Information Systems Department, Registrar’s Office, Business and Finance Office, Alumni Records, and Creative Department',
      '• Digital Files (university event and yearbook photos, college/department activity photos, layouts, graphics, animations, social media files, promotional/live/interview videos, digital magazines and newspaper files)',
      '• Colleges, Departments, and Offices',
      '• Health and Medical Records',
      '• Guidance Evaluation Records',
    ],
    trailingParagraphs: [
      'The retention periods for these records vary depending on the function and regulatory requirements of each office. For example, transcripts of records are considered permanent and are retained indefinitely, as required by law, while temporary information is securely disposed of once no longer necessary.',
      'All University units that store or handle personal data are required to implement physical, technical, and organizational safeguards to restrict access and usage exclusively to authorized personnel for legitimate purposes.',
    ],
  },
  {
    heading: 'VI. SHARING OF INFORMATION',
    paragraphs: [
      'The University shares personal information in accordance with the law, limited to educational, administrative, research, safety, and statistical purposes. This includes, but is not limited to:',
    ],
    list: [
      'a. References for prospective employers',
      'b. Determination of student awards and evaluation of scholarship eligibility',
      'c. Requirements mandated by CHED, DepEd, and the Bureau of Immigration for foreign students',
      'd. Documentation of student activities, university events, promotions, public advisories, and news articles',
      'e. Inter-office memorandums and requirements associated with national conventions or workshop organizers',
      'f. Subpoenas issued for court compliance and safety and security purposes',
    ],
  },
  {
    heading: 'VII. RIGHTS OF DATA SUBJECT',
    paragraphs: [
      'As the Data Subject, you are afforded the following rights under the Data Privacy Act of 2012:',
    ],
    list: [
      'a. Be informed whether personal information pertaining to you shall be, is being, or has been processed;',
      'b. Be furnished with the description, purposes, scope and method of processing, recipients, automated access methods, controller identity and contact details, retention period, and your rights to access, correction, and complaint before the Commission;',
      'c. Reasonable access upon demand to the contents, sources, recipients, processing manner, disclosure reasons, automated decision basis, last access/modification date, and controller identity and address;',
      'd. Dispute any inaccuracy or error in personal information and have the personal information controller correct it accordingly;',
      'e. Suspend, withdraw, or order the blocking, removal, or destruction of personal information upon discovery and substantial proof that it is incomplete, outdated, false, unlawfully obtained, used for unauthorized purposes, or no longer necessary;',
      'f. Be indemnified for damages sustained due to inaccurate, incomplete, outdated, false, unlawfully obtained, or unauthorized use of personal information.',
    ],
  },
  {
    heading: 'VIII. AMENDMENTS AND REVISIONS',
    paragraphs: [
      'This Privacy Policy has been drafted in accordance with the Data Privacy Act of 2012. Any amendments or revisions to this policy shall be in consultation with the University Administration.',
    ],
  },
  {
    heading: 'IX. COMPLAINTS',
    paragraphs: [
      'For any complaints, concerns, or questions regarding the collection and use of your personal information, you can contact our Data Protection Officer at dpo@foundationu.com.',
    ],
  },
  {
    heading: 'X. EFFECTIVITY',
    paragraphs: [
      'This Privacy Policy shall take effect immediately upon posting on the University website and, when applicable, through other means of communication. This Privacy Policy shall also be included in the terms and conditions that new and continuing students of Foundation University must agree to via the Data Privacy Consent Form prior to official enrollment.',
    ],
  },
];
