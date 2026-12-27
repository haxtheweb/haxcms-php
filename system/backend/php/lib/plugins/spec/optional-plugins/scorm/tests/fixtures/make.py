"""Writes the packages the tests use. Run it here after changing one: python3 make.py"""
import zipfile

HEAD = {
    "1.2": '<manifest identifier="M" version="1" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2"><metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>',
    "2004": '<manifest identifier="M" xmlns="http://www.imsglobal.org/xsd/imscp_v1p1" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3" xmlns:imsss="http://www.imsglobal.org/xsd/imsss"><metadata><schema>ADL SCORM</schema><schemaversion>2004 4th Edition</schemaversion></metadata>',
}


def package(name, files):
    with zipfile.ZipFile(name, "w", zipfile.ZIP_DEFLATED) as z:
        for path, data in files.items():
            z.writestr(zipfile.ZipInfo(path, (2026, 12, 1, 0, 0, 0)), data)


def manifest(version, items, resources, attrs="", res=""):
    return f'<?xml version="1.0" encoding="UTF-8"?>\n<!-- <manifest> in a comment is not one -->\n{HEAD[version]}<organizations default="B"><organization identifier="A"><title>Not this one</title></organization><organization identifier="B"><title>Lab &amp; safety</title>{items}</organization></organizations><resources{res}>{resources}</resources></manifest>'


# SCORM 1.2: a passing score, launch data, a second page, a Latin-1 page, a piece of markup, names a site cannot keep
package("scorm12.zip", {
    "imsmanifest.xml": manifest(
        "1.2",
        '<item identifier="I" identifierref="R" parameters="?lang=en"><title>Fume hoods &#38; you</title><adlcp:masteryscore>80</adlcp:masteryscore><adlcp:datafromlms>mode=short</adlcp:datafromlms></item>',
        '<resource identifier="R" type="webcontent" adlcp:scormtype="sco" href="lesson/start%2Dhere.html"><file href="lesson/start-here.html"/></resource><resource identifier="S" type="webcontent" adlcp:scormtype="asset" href="lesson/two.html"/>'),
    "lesson/start-here.html": b'<!DOCTYPE html>\r\n<html lang="fr"><head data-x="1"><meta charset="iso-8859-1"><title>S\xe9curit\xe9</title><script src="run.js"></script></head><body><p>Caf\xe9</p></body></html>',
    "lesson/two.html": '<html><body>Two</body></html>',
    "lesson/part.html": '<p>A piece the course loads itself</p>',
    "lesson/run.js": 'window.ran = true;',
    "shared/logo.svg": '<svg xmlns="http://www.w3.org/2000/svg"/>',
    "shared/my photo.png": 'x',
    "shared/run.php": '<?php echo 1;',
    "__MACOSX/._x": 'x',
    ".DS_Store": 'x',
})

# SCORM 2004 zipped as a folder: a base, a scaled passing score, no head in the page, single quotes, CDATA
package("scorm2004.zip", {
    "my-course/imsmanifest.xml": manifest(
        "2004",
        "<item identifier='I' identifierref='R'><title><![CDATA[Knots <and> hitches]]></title><imsss:sequencing><imsss:objectives><imsss:primaryObjective satisfiedByMeasure='true'><imsss:minNormalizedMeasure>0.7</imsss:minNormalizedMeasure></imsss:primaryObjective></imsss:objectives></imsss:sequencing></item>",
        "<resource identifier='R' type='webcontent' adlcp:scormType='sco' href='index.html?x=1#top'/>", res=" xml:base='content/'"),
    "my-course/content/index.html": '<!doctype html><title>Knots</title><iframe src="inner.html"></iframe>',
    "my-course/content/inner.html": '<html><head></head><body>Inner</body></html>',
})

two = '<item identifier="I1" identifierref="R1"><title>One</title></item><item identifier="I2" identifierref="R2"><title>Two</title></item>'
sco = '<resource identifier="R1" adlcp:scormtype="sco" href="a.html"/><resource identifier="R2" adlcp:scormtype="sco" href="b.html"/>'
package("two-lessons.zip", {"imsmanifest.xml": manifest("1.2", two, sco), "a.html": "a", "b.html": "b"})
package("outside.zip", {"imsmanifest.xml": manifest("1.2", "", '<resource identifier="R" adlcp:scormtype="sco" href="../../a.html"/>'), "a.html": "a"})
package("elsewhere.zip", {"imsmanifest.xml": manifest("1.2", "", '<resource identifier="R" adlcp:scormtype="sco" href="https://example.org/a.html"/>')})
package("missing-page.zip", {"imsmanifest.xml": manifest("1.2", "", '<resource identifier="R" adlcp:scormtype="sco" href="a.html"/>')})
package("bad-name.zip", {"imsmanifest.xml": manifest("1.2", "", '<resource identifier="R" adlcp:scormtype="sco" href="my%20start.html"/>'), "my start.html": "a", "ok.js": "1"})
package("cartridge.zip", {"imsmanifest.xml": '<manifest identifier="C"><metadata><schema>IMS Common Cartridge</schema><schemaversion>1.3.0</schemaversion></metadata></manifest>'})
package("not-scorm.zip", {"index.html": "<p>Hello</p>"})
