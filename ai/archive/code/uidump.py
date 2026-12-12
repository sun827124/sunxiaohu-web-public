"""从 uiautomator dump 里找控件中心坐标（正确处理 UTF-8）。"""
import re
import subprocess
import sys
import xml.etree.ElementTree as ET


def dump(serial, remote="/sdcard/ui.xml", local="ui.xml"):
    subprocess.run(["adb", "-s", serial, "shell", f"uiautomator dump {remote}"],
                   capture_output=True, timeout=60)
    subprocess.run(["adb", "-s", serial, "pull", remote, local],
                   capture_output=True, timeout=60)
    return local


def nodes(local="ui.xml"):
    tree = ET.parse(local)
    out = []
    for n in tree.iter("node"):
        b = n.get("bounds", "")
        m = re.match(r"\[(\d+),(\d+)\]\[(\d+),(\d+)\]", b)
        if not m:
            continue
        x1, y1, x2, y2 = map(int, m.groups())
        out.append({
            "text": n.get("text", ""),
            "desc": n.get("content-desc", ""),
            "cls": n.get("class", ""),
            "clickable": n.get("clickable") == "true",
            "bounds": (x1, y1, x2, y2),
            "center": ((x1 + x2) // 2, (y1 + y2) // 2),
            "size": (x2 - x1, y2 - y1),
        })
    return out


if __name__ == "__main__":
    serial = sys.argv[1]
    kw = sys.argv[2] if len(sys.argv) > 2 else None
    dump(serial)
    for n in nodes():
        if n["size"][0] <= 0 or n["size"][1] <= 0:
            continue
        label = n["text"] or n["desc"]
        if kw and kw not in label:
            continue
        print(f"{label!r:32s} center={n['center']} size={n['size']} clickable={n['clickable']}")
