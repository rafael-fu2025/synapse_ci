#!/usr/bin/env python3
"""Build SYNAPSE-BlackBox-Testing-Defense.{docx,pdf} from the Revised Markdown spec.

Parses ``papers/blackbox/SYNAPSE-BlackBox-Testing-Defense-Revised.md`` (Sections A-I,
71 cases) and renders a clean US-Letter Times New Roman Word & PDF evaluation sheet
matching the panel black-box layout.
"""

from __future__ import annotations

import argparse
import dataclasses
import html
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import Any, Sequence

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

import docx_template
import publish
import secure_io

Document = docx_template.Document
WD_ALIGN_VERTICAL = docx_template.WD_ALIGN_VERTICAL
WD_ALIGN_PARAGRAPH = docx_template.WD_ALIGN_PARAGRAPH
Inches = docx_template.Inches
Pt = docx_template.Pt

REVISED_MD_REL = "papers/blackbox/SYNAPSE-BlackBox-Testing-Defense-Revised.md"
OUT_DOCX_REL = "papers/blackbox/SYNAPSE-BlackBox-Testing-Defense.docx"
OUT_PDF_REL = "papers/blackbox/SYNAPSE-BlackBox-Testing-Defense.pdf"

# 7.10" content width on US Letter with 0.70" margins (12240 - 2*1008 = 10224 dxa)
MARGIN_IN = 0.70
COL_WIDTHS = (1080, 1656, 3384, 2376, 648, 1080)  # sum = 10224 dxa

SECTION_RE = re.compile(r"^##\s+Section\s+([A-Z])\s+[—-]\s+(.+?)(?:\s+\(\d+\s+cases?\))?\s*$")
ROW_RE = re.compile(r"^\|\s*\*\*([A-Z]+-\d+)\*\*\s*\|(.+)\|\s*$")
STEP_SPLIT_RE = re.compile(r"<br\s*/?>", re.IGNORECASE)


@dataclasses.dataclass(frozen=True)
class RevisedCase:
    case_id: str
    role: str
    module_function: str
    scenario: str
    steps: list[str]
    expected: str
    remarks: str


@dataclasses.dataclass(frozen=True)
class RevisedSection:
    letter: str
    title: str
    cases: list[RevisedCase]


def _clean_cell_text(raw: str) -> str:
    text = html.unescape(raw.strip())
    text = re.sub(r"`([^`]+)`", r"\1", text)
    text = re.sub(r"\*\*([^*]+)\*\*", r"\1", text)
    text = re.sub(r"\s{2,}", " ", text)
    return text.strip()


def parse_revised_markdown(md_path: Path) -> list[RevisedSection]:
    lines = md_path.read_text(encoding="utf-8").splitlines()
    sections: list[RevisedSection] = []
    current: RevisedSection | None = None

    for line in lines:
        sec_match = SECTION_RE.match(line.strip())
        if sec_match:
            current = RevisedSection(
                letter=sec_match.group(1).strip(),
                title=sec_match.group(2).strip(),
                cases=[],
            )
            sections.append(current)
            continue

        if current is None:
            continue

        row_match = ROW_RE.match(line.strip())
        if not row_match:
            continue

        case_id = row_match.group(1).strip()
        rest_cols = [part.strip() for part in line.strip().strip("|").split("|")]
        if len(rest_cols) != 7:
            raise ValueError(f"{case_id}: expected 7 markdown table columns, got {len(rest_cols)}")

        role = _clean_cell_text(rest_cols[1])
        module_fn = _clean_cell_text(rest_cols[2])
        scenario = _clean_cell_text(rest_cols[3])
        steps_raw = [
            _clean_cell_text(part)
            for part in STEP_SPLIT_RE.split(rest_cols[4])
            if _clean_cell_text(part)
        ]
        expected = _clean_cell_text(rest_cols[5])
        remarks = _clean_cell_text(rest_cols[6])

        if not scenario or not steps_raw or not expected:
            raise ValueError(f"{case_id}: missing scenario, steps, or expected result")

        current.cases.append(
            RevisedCase(
                case_id=case_id,
                role=role,
                module_function=module_fn,
                scenario=scenario,
                steps=steps_raw,
                expected=expected,
                remarks=remarks,
            )
        )

    if not sections:
        raise ValueError("No test sections parsed from revised markdown.")
    for sec in sections:
        if not sec.cases:
            raise ValueError(f"Section {sec.letter} has zero cases.")
    return sections


def _configure_footer(section: Any) -> None:
    footer = section.footer
    footer.is_linked_to_previous = False
    p = docx_template._add_styled_paragraph(
        footer,
        "Page ",
        size_pt=9.5,
        color=docx_template.FOOTER_GRAY,
        align=WD_ALIGN_PARAGRAPH.RIGHT,
        space_before_pt=0.0,
        space_after_pt=0.0,
        line_spacing=1.0,
        replace_first=True,
    )
    docx_template._append_field(p, "PAGE", size_pt=9.5, color=docx_template.FOOTER_GRAY)
    r_of = p.add_run(" of ")
    docx_template._format_run(r_of, size_pt=9.5, color=docx_template.FOOTER_GRAY)
    docx_template._append_field(p, "NUMPAGES", size_pt=9.5, color=docx_template.FOOTER_GRAY)


def build_revised_docx(sections: list[RevisedSection], output_path: Path) -> Path:
    doc = Document()
    core = doc.core_properties
    core.title = "SYNAPSE — Black Box Testing (Revised)"
    core.author = "SYNAPSE Capstone Team"
    core.comments = "Post-partial-black-box revised 71-case defense evaluation sheet (Sections A-I)."
    core.created = docx_template.FIXED_TIMESTAMP
    core.modified = docx_template.FIXED_TIMESTAMP

    normal = doc.styles["Normal"]
    normal.font.name = "Times New Roman"
    normal.font.size = Pt(10.5)
    normal.font.color.rgb = docx_template.BLACK
    normal.paragraph_format.space_before = Pt(0)
    normal.paragraph_format.space_after = Pt(4)
    normal.paragraph_format.line_spacing = 1.12
    normal_rpr = normal._element.get_or_add_rPr()
    normal_rfonts = normal_rpr.find(docx_template.qn("w:rFonts"))
    if normal_rfonts is None:
        normal_rfonts = docx_template.OxmlElement("w:rFonts")
        normal_rpr.insert(0, normal_rfonts)
    for attr in ("w:ascii", "w:hAnsi", "w:cs", "w:eastAsia"):
        normal_rfonts.set(docx_template.qn(attr), "Times New Roman")

    sec_props = doc.sections[0]
    sec_props.page_width = Inches(8.5)
    sec_props.page_height = Inches(11.0)
    sec_props.top_margin = Inches(MARGIN_IN)
    sec_props.bottom_margin = Inches(MARGIN_IN)
    sec_props.left_margin = Inches(MARGIN_IN)
    sec_props.right_margin = Inches(MARGIN_IN)
    sec_props.header_distance = Inches(0.35)
    sec_props.footer_distance = Inches(0.35)
    _configure_footer(sec_props)

    docx_template._add_styled_paragraph(
        doc,
        "Black Box Testing",
        size_pt=13.0,
        bold=True,
        space_before_pt=0.0,
        space_after_pt=4.0,
        line_spacing=1.15,
        keep_with_next=True,
    )

    intro = (
        "Black Box Testing evaluated SYNAPSE\u2019s functional correctness based on user inputs and "
        "expected outputs, without examining internal code or system implementation. The testing "
        "focuses on verifying that the web and mobile application modules behave as expected when "
        "students, employees, clinic personnel, guidance counsellors, interns, and administrators "
        "interact with authentication, personal self-service, clinical encounters and pharmacy "
        "inventory, counselling and official OGC controlled forms, interdepartmental and employee "
        "referrals, team collaboration, archive and intern governance, reporting, tamper-evident "
        "audit logs, AI insights, and notification/mobile features against the consolidated "
        "humus_db database."
    )
    docx_template._add_styled_paragraph(
        doc,
        intro,
        size_pt=10.5,
        align=WD_ALIGN_PARAGRAPH.LEFT,
        space_before_pt=0.0,
        space_after_pt=8.0,
        line_spacing=1.12,
    )

    headers = (
        "Test\nCase ID",
        "Module /\nFunction",
        "Test Scenario",
        "Expected Results",
        "Pass",
        "Remarks",
    )

    for sec_idx, section in enumerate(sections):
        docx_template._add_styled_paragraph(
            doc,
            f"{section.letter}. {section.title}",
            size_pt=11.0,
            bold=True,
            space_before_pt=4.0 if sec_idx == 0 else 8.0,
            space_after_pt=4.0,
            line_spacing=1.15,
            keep_with_next=True,
        )

        # +2 rows for header and sign-off footer
        table = doc.add_table(rows=len(section.cases) + 2, cols=6)
        docx_template._configure_fixed_table(table, COL_WIDTHS)

        hdr_row = table.rows[0]
        docx_template._set_row_flags(hdr_row, cant_split=True, tbl_header=True)
        for col_idx, heading in enumerate(headers):
            cell = hdr_row.cells[col_idx]
            docx_template._set_cell_width(cell, COL_WIDTHS[col_idx])
            docx_template._set_cell_shading(cell, "000000")
            docx_template._set_cell_margins(cell, top=70, bottom=70, left=80, right=80)
            cell.vertical_alignment = WD_ALIGN_VERTICAL.CENTER
            lines_hdr = heading.split("\n")
            p = docx_template._add_styled_paragraph(
                cell,
                lines_hdr[0],
                size_pt=9.5,
                bold=True,
                color=docx_template.WHITE,
                align=WD_ALIGN_PARAGRAPH.CENTER,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.08,
                replace_first=True,
            )
            for extra_line in lines_hdr[1:]:
                p2 = docx_template._add_styled_paragraph(
                    cell,
                    extra_line,
                    size_pt=9.5,
                    bold=True,
                    color=docx_template.WHITE,
                    align=WD_ALIGN_PARAGRAPH.CENTER,
                    space_before_pt=0.0,
                    space_after_pt=0.0,
                    line_spacing=1.08,
                )
                del p2
            del p

        for row_idx, case in enumerate(section.cases, start=1):
            row = table.rows[row_idx]
            docx_template._set_row_flags(row, cant_split=True, tbl_header=False)
            for col_idx in range(6):
                cell = row.cells[col_idx]
                docx_template._set_cell_width(cell, COL_WIDTHS[col_idx])
                docx_template._set_cell_margins(cell, top=60, bottom=60, left=80, right=80)
                cell.vertical_alignment = (
                    WD_ALIGN_VERTICAL.CENTER if col_idx == 4 else WD_ALIGN_VERTICAL.TOP
                )

            docx_template._add_styled_paragraph(
                row.cells[0],
                case.case_id,
                size_pt=9.5,
                bold=True,
                align=WD_ALIGN_PARAGRAPH.CENTER,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.08,
                replace_first=True,
            )
            docx_template._add_styled_paragraph(
                row.cells[1],
                case.module_function,
                size_pt=9.5,
                bold=True,
                align=WD_ALIGN_PARAGRAPH.LEFT,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.08,
                replace_first=True,
            )

            p_scen = docx_template._add_styled_paragraph(
                row.cells[2],
                case.scenario,
                size_pt=9.5,
                align=WD_ALIGN_PARAGRAPH.LEFT,
                space_before_pt=0.0,
                space_after_pt=1.5,
                line_spacing=1.08,
                replace_first=True,
            )
            del p_scen
            docx_template._add_styled_paragraph(
                row.cells[2],
                "Test Steps:",
                size_pt=9.5,
                bold=False,
                align=WD_ALIGN_PARAGRAPH.LEFT,
                space_before_pt=1.0,
                space_after_pt=1.0,
                line_spacing=1.08,
            )
            for s_idx, step_line in enumerate(case.steps):
                docx_template._add_styled_paragraph(
                    row.cells[2],
                    step_line,
                    size_pt=9.5,
                    align=WD_ALIGN_PARAGRAPH.LEFT,
                    space_before_pt=0.0,
                    space_after_pt=0.0 if s_idx == len(case.steps) - 1 else 1.0,
                    line_spacing=1.08,
                )

            docx_template._add_styled_paragraph(
                row.cells[3],
                case.expected,
                size_pt=9.5,
                align=WD_ALIGN_PARAGRAPH.LEFT,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.08,
                replace_first=True,
            )

            docx_template._add_styled_paragraph(
                row.cells[4],
                "\u2610",
                size_pt=13.0,
                align=WD_ALIGN_PARAGRAPH.CENTER,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.0,
                replace_first=True,
            )

            docx_template._add_styled_paragraph(
                row.cells[5],
                case.remarks,
                size_pt=9.0,
                align=WD_ALIGN_PARAGRAPH.LEFT,
                space_before_pt=0.0,
                space_after_pt=0.0,
                line_spacing=1.08,
                replace_first=True,
            )

        # Sign-off row
        sign_row = table.rows[-1]
        docx_template._set_row_flags(sign_row, cant_split=True, tbl_header=False)
        left_merged = sign_row.cells[0].merge(sign_row.cells[3])
        right_merged = sign_row.cells[4].merge(sign_row.cells[5])
        docx_template._set_cell_width(left_merged, sum(COL_WIDTHS[:4]))
        docx_template._set_cell_width(right_merged, sum(COL_WIDTHS[4:]))
        docx_template._set_cell_margins(left_merged, top=70, bottom=70, left=80, right=80)
        docx_template._set_cell_margins(right_merged, top=70, bottom=70, left=80, right=80)
        left_merged.vertical_alignment = WD_ALIGN_VERTICAL.TOP
        right_merged.vertical_alignment = WD_ALIGN_VERTICAL.TOP

        docx_template._add_styled_paragraph(
            left_merged,
            "Test executed by:",
            size_pt=9.5,
            bold=True,
            space_before_pt=0.0,
            space_after_pt=14.0,
            line_spacing=1.08,
            replace_first=True,
        )
        docx_template._add_styled_paragraph(
            right_merged,
            "Test Executed",
            size_pt=9.5,
            bold=True,
            space_before_pt=0.0,
            space_after_pt=8.0,
            line_spacing=1.08,
            replace_first=True,
        )
        docx_template._add_styled_paragraph(
            right_merged,
            "Date:",
            size_pt=9.5,
            bold=True,
            space_before_pt=0.0,
            space_after_pt=0.0,
            line_spacing=1.08,
        )

        if sec_idx < len(sections) - 1:
            docx_template._add_styled_paragraph(
                doc, "", size_pt=9.5, space_before_pt=0.0, space_after_pt=6.0, line_spacing=1.0
            )

    doc.save(str(output_path))
    return output_path


def _find_libreoffice() -> str:
    for candidate_name in ("libreoffice", "soffice"):
        found = shutil.which(candidate_name)
        if found:
            return found
    for win_path in (
        Path(r"C:\Program Files\LibreOffice\program\soffice.exe"),
        Path(r"C:\Program Files (x86)\LibreOffice\program\soffice.exe"),
    ):
        if win_path.is_file():
            return str(win_path)
    raise RuntimeError("LibreOffice (soffice.exe) was not found on PATH or standard install locations.")


def publish_revised_defense(root: Path) -> tuple[Path, Path]:
    root = secure_io.absolute_lexical(root)
    secure_io.verify_absolute_directory(root)

    md_path = root / REVISED_MD_REL
    sections = parse_revised_markdown(md_path)
    libreoffice = _find_libreoffice()

    out_docx = root / OUT_DOCX_REL
    out_pdf = root / OUT_PDF_REL
    archive_path = root / "papers" / "blackbox" / "archive" / "2026-11-02"
    publish._protect_archive((out_docx, out_pdf), archive_path, root)

    stage_parent = out_docx.parent
    secure_io.verify_directory(root, stage_parent)
    with tempfile.TemporaryDirectory(prefix=".blackbox-revised-", dir=stage_parent) as temporary:
        stage = Path(temporary)
        home = stage / "home"
        resource = stage / "resource-empty"
        home.mkdir(mode=0o700)
        resource.mkdir(mode=0o700)

        staged_docx = stage / out_docx.name
        staged_pdf = stage / out_pdf.name
        build_revised_docx(sections, staged_docx)
        docx_payload = publish._validate_docx(staged_docx, stage)

        environment = publish._safe_subprocess_environment(home)
        user_installation = (home / "libreoffice-profile").as_uri()
        result = subprocess.run(
            [
                libreoffice,
                f"-env:UserInstallation={user_installation}",
                "--headless",
                "--nologo",
                "--nodefault",
                "--nolockcheck",
                "--norestore",
                "--convert-to",
                "pdf:writer_pdf_Export",
                "--outdir",
                str(stage),
                str(staged_docx),
            ],
            cwd=str(resource),
            env=environment,
            capture_output=True,
            text=True,
            check=False,
        )
        if result.returncode != 0:
            raise RuntimeError(
                f"LibreOffice conversion failed ({result.returncode}): {result.stderr or result.stdout}"
            )
        pdf_payload = publish._validate_pdf(staged_pdf, stage)
        publish._protect_archive((out_docx, out_pdf), archive_path, root)
        publish._publish_transaction(root, {out_docx: docx_payload, out_pdf: pdf_payload})

    total_cases = sum(len(sec.cases) for sec in sections)
    print(f"Published Revised Defense Sheet: {len(sections)} sections, {total_cases} cases.")
    print(f"DOCX: {out_docx}")
    print(f"PDF:  {out_pdf}")
    return out_docx, out_pdf


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2], help="repository root")
    args = parser.parse_args(argv)
    publish_revised_defense(args.root)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
