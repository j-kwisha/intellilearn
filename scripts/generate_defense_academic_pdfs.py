"""Generate the PDF lesson modules and individual-activity briefs used by the defense dataset."""

from __future__ import annotations

import json
import re
from pathlib import Path

from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER, TA_LEFT
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import mm
from reportlab.platypus import (
    BaseDocTemplate,
    Frame,
    HRFlowable,
    KeepTogether,
    PageTemplate,
    Paragraph,
    Spacer,
    Table,
    TableStyle,
)


ROOT = Path(__file__).resolve().parents[1]
SPEC_PATH = ROOT / "database" / "seeders" / "data" / "defense_academic_content.json"
OUTPUT_DIR = ROOT / "database" / "seeders" / "assets" / "defense-academic"

NAVY = colors.HexColor("#16325C")
BLUE = colors.HexColor("#356AE6")
TEAL = colors.HexColor("#148F84")
INK = colors.HexColor("#1E293B")
MUTED = colors.HexColor("#5B677A")
PALE = colors.HexColor("#EEF4FF")
LINE = colors.HexColor("#D7E0ED")
WHITE = colors.white


def slug(value: str) -> str:
    return re.sub(r"[^a-z0-9]+", "-", value.lower()).strip("-")


def styles():
    base = getSampleStyleSheet()
    return {
        "course": ParagraphStyle("Course", parent=base["Normal"], fontName="Helvetica-Bold", fontSize=9,
                                 leading=12, textColor=BLUE, spaceAfter=3),
        "title": ParagraphStyle("Title", parent=base["Title"], fontName="Helvetica-Bold", fontSize=22,
                                leading=27, textColor=NAVY, spaceAfter=8),
        "subtitle": ParagraphStyle("Subtitle", parent=base["Normal"], fontName="Helvetica", fontSize=10,
                                   leading=15, textColor=MUTED, spaceAfter=12),
        "heading": ParagraphStyle("Heading", parent=base["Heading2"], fontName="Helvetica-Bold", fontSize=12,
                                  leading=15, textColor=NAVY, spaceBefore=8, spaceAfter=5),
        "body": ParagraphStyle("Body", parent=base["BodyText"], fontName="Helvetica", fontSize=9.5,
                               leading=14, textColor=INK, spaceAfter=5),
        "bullet": ParagraphStyle("Bullet", parent=base["BodyText"], fontName="Helvetica", fontSize=9.3,
                                 leading=13.5, leftIndent=12, firstLineIndent=-7, bulletIndent=2,
                                 textColor=INK, spaceAfter=4),
        "callout": ParagraphStyle("Callout", parent=base["BodyText"], fontName="Helvetica", fontSize=9.3,
                                  leading=14, textColor=INK),
        "footer": ParagraphStyle("Footer", parent=base["Normal"], fontName="Helvetica", fontSize=8,
                                 alignment=TA_CENTER, textColor=MUTED),
        "small": ParagraphStyle("Small", parent=base["Normal"], fontName="Helvetica", fontSize=8.5,
                                leading=12, textColor=MUTED),
        "table_head": ParagraphStyle("TableHead", parent=base["Normal"], fontName="Helvetica-Bold",
                                     fontSize=8.5, leading=11, textColor=WHITE, alignment=TA_LEFT),
    }


def page_decorator(canvas, doc):
    canvas.saveState()
    width, height = A4
    canvas.setFillColor(NAVY)
    canvas.rect(0, height - 14 * mm, width, 14 * mm, stroke=0, fill=1)
    canvas.setFillColor(BLUE)
    canvas.rect(0, height - 15.5 * mm, width, 1.5 * mm, stroke=0, fill=1)
    canvas.setFont("Helvetica-Bold", 8)
    canvas.setFillColor(WHITE)
    canvas.drawString(18 * mm, height - 9 * mm, "INTELLILEARN COURSE MATERIAL")
    canvas.setStrokeColor(LINE)
    canvas.line(18 * mm, 14 * mm, width - 18 * mm, 14 * mm)
    canvas.setFont("Helvetica", 8)
    canvas.setFillColor(MUTED)
    canvas.drawString(18 * mm, 9 * mm, "Prepared for the IntelliLearn title-defense dataset")
    canvas.drawRightString(width - 18 * mm, 9 * mm, f"Page {doc.page}")
    canvas.restoreState()


def document(path: Path):
    path.parent.mkdir(parents=True, exist_ok=True)
    doc = BaseDocTemplate(
        str(path), pagesize=A4, rightMargin=18 * mm, leftMargin=18 * mm,
        topMargin=24 * mm, bottomMargin=19 * mm,
        title=path.stem.replace("-", " ").title(), author="IntelliLearn",
    )
    frame = Frame(doc.leftMargin, doc.bottomMargin, doc.width, doc.height, id="normal")
    doc.addPageTemplates([PageTemplate(id="course", frames=frame, onPage=page_decorator)])
    return doc


def callout(label: str, text: str, s):
    content = Paragraph(f"<b>{label}</b><br/>{text}", s["callout"])
    table = Table([[content]], colWidths=[174 * mm], hAlign="LEFT")
    table.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, -1), PALE),
        ("BOX", (0, 0), (-1, -1), 0.7, colors.HexColor("#B7C9E8")),
        ("LEFTPADDING", (0, 0), (-1, -1), 10), ("RIGHTPADDING", (0, 0), (-1, -1), 10),
        ("TOPPADDING", (0, 0), (-1, -1), 9), ("BOTTOMPADDING", (0, 0), (-1, -1), 9),
    ]))
    return table


def add_bullets(story, items, s):
    for item in items:
        story.append(Paragraph(f"- {item}", s["bullet"]))


def build_module(course, lesson, module, lesson_index: int, module_index: int, output: Path):
    s = styles()
    story = [
        Spacer(1, 4 * mm),
        Paragraph(f"{course['code']}  |  {course['title']}", s["course"]),
        Paragraph(module["title"], s["title"]),
        Paragraph(f"Lesson {lesson_index}: {lesson['title']} &nbsp;&nbsp;-&nbsp;&nbsp; Module {module_index} of {len(lesson['modules'])}", s["subtitle"]),
        HRFlowable(width="100%", thickness=1, color=LINE, spaceAfter=10),
        Paragraph("Module overview", s["heading"]),
        Paragraph(module["summary"], s["body"]),
        Paragraph("Learning objectives", s["heading"]),
    ]
    add_bullets(story, module["objectives"], s)
    story.append(Paragraph("Core concepts", s["heading"]))
    add_bullets(story, module["concepts"], s)
    story.extend([
        Spacer(1, 3),
        callout("Applied example", module["example"], s),
        Paragraph("Practice task", s["heading"]),
        Paragraph(module["practice"], s["body"]),
        Paragraph("Key terms", s["heading"]),
        Paragraph(" &nbsp;-&nbsp; ".join(module["key_terms"]), s["body"]),
        Paragraph("Quick check", s["heading"]),
    ])
    add_bullets(story, module["quick_check"], s)
    story.append(Spacer(1, 5))
    story.append(Paragraph("Use the module concepts and the applied example when completing the linked assessment.", s["small"]))
    document(output).build(story)


def build_activity(course, assessment, output: Path):
    s = styles()
    data = assessment["assignment"]
    story = [
        Spacer(1, 4 * mm),
        Paragraph(f"{course['code']}  |  {course['title']}", s["course"]),
        Paragraph(assessment["title"], s["title"]),
        Paragraph(f"Individual Activity  |  50 points  |  Instructor: {course['instructor']}", s["subtitle"]),
        HRFlowable(width="100%", thickness=1, color=LINE, spaceAfter=10),
        callout("Activity overview", data["overview"], s),
        Paragraph("Required tasks", s["heading"]),
    ]
    add_bullets(story, data["tasks"], s)
    story.append(Paragraph("Submission package", s["heading"]))
    add_bullets(story, data["deliverables"], s)
    story.append(Paragraph("Assessment criteria", s["heading"]))
    rows = [[Paragraph("Criterion", s["table_head"]), Paragraph("Weight", s["table_head"])]]
    for criterion in data["criteria"]:
        label, weight = criterion.rsplit(" - ", 1)
        rows.append([Paragraph(label, s["body"]), Paragraph(weight, s["body"])])
    table = Table(rows, colWidths=[140 * mm, 34 * mm], repeatRows=1)
    table.setStyle(TableStyle([
        ("BACKGROUND", (0, 0), (-1, 0), NAVY),
        ("GRID", (0, 0), (-1, -1), 0.5, LINE),
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING", (0, 0), (-1, -1), 8), ("RIGHTPADDING", (0, 0), (-1, -1), 8),
        ("TOPPADDING", (0, 0), (-1, -1), 7), ("BOTTOMPADDING", (0, 0), (-1, -1), 7),
    ]))
    story.extend([
        table,
        Paragraph("Submission instructions", s["heading"]),
        Paragraph("Upload one completed PDF, DOCX, PPT, or PPTX file through the assessment page before the deadline. Verify that the file opens correctly and that all diagrams and tables are readable.", s["body"]),
        callout("Academic integrity", "Use your own analysis and acknowledge any external sources, datasets, diagrams, or tools used in the work.", s),
    ])
    document(output).build(story)


def main():
    spec = json.loads(SPEC_PATH.read_text(encoding="utf-8"))
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    expected = set()
    for course in spec["courses"]:
        course_dir = OUTPUT_DIR / slug(course["code"])
        for lesson_index, lesson_data in enumerate(course["lessons"], start=1):
            for module_index, module_data in enumerate(lesson_data["modules"], start=1):
                name = f"lesson-{lesson_index:02d}-module-{module_index:02d}-{slug(module_data['title'])}.pdf"
                path = course_dir / name
                build_module(course, lesson_data, module_data, lesson_index, module_index, path)
                expected.add(path.resolve())
        for assessment_data in course["assessments"]:
            if assessment_data["type"] != "individual_activity":
                continue
            path = course_dir / f"activity-{slug(assessment_data['title'])}.pdf"
            build_activity(course, assessment_data, path)
            expected.add(path.resolve())

    for stale in OUTPUT_DIR.rglob("*.pdf"):
        if stale.resolve() not in expected:
            stale.unlink()
    print(f"Generated {len(expected)} PDFs in {OUTPUT_DIR}")


if __name__ == "__main__":
    main()
