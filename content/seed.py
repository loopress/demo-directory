# Seeds the directory's content on a site: valleys, grades, features, fells, trails, wardens and
# their condition reports. Content, which Loopress never syncs (it ships the post types,
# taxonomies, ACF fields, role and routes, not the trails themselves). Idempotent: a term, post or
# user that already exists (same slug or username) is left as it is.
#
#   python3 content/seed.py https://site.example admin "<application password>" [--scale 1|10|100] [--ca-file FILE]
#
# --scale N (default 1) writes N copies of every trail and its reports: the 14 real walks, then
# "<name>, survey 2" and so on, the same data under new slugs. For load tests, not for a real site.
import argparse, base64, json, mimetypes, secrets, ssl, sys, urllib.error, urllib.parse, urllib.request
from pathlib import Path

parser = argparse.ArgumentParser(description="Seed the Fell Register content through the REST API.")
parser.add_argument("url")
parser.add_argument("user")
parser.add_argument("password", help="an application password of an administrator")
parser.add_argument("--scale", type=int, choices=[1, 10, 100], default=1)
parser.add_argument("--ca-file")
args = parser.parse_args()

context = ssl.create_default_context(cafile=args.ca_file) if args.ca_file else None
here = Path(__file__).parent
data = json.loads((here / "directory.json").read_text())
auth = "Basic " + base64.b64encode(f"{args.user}:{args.password}".encode()).decode()


def call(path, method="GET", body=None, headers=None):
    payload = body if isinstance(body, bytes) or body is None else json.dumps(body).encode()
    request = urllib.request.Request(f"{args.url.rstrip('/')}/wp-json/wp/v2/{path}", data=payload, method=method,
                                     headers={"Authorization": auth, "Content-Type": "application/json", **(headers or {})})
    try:
        return json.load(urllib.request.urlopen(request, context=context))
    except urllib.error.HTTPError as error:
        sys.exit(f"{method} {path}: {error.code} {error.read().decode()[:300]}")


def find(path, slug):
    found = call(f"{path}?slug={urllib.parse.quote(slug)}&status=any&context=edit&per_page=1")
    return found[0]["id"] if found else None


def term(taxonomy, entry):
    found = call(f"{taxonomy}?slug={entry['slug']}")
    return found[0]["id"] if found else call(taxonomy, "POST", entry)["id"]


valleys = {v["slug"]: term("valley", v) for v in data["valleys"]}
grades = {g["slug"]: term("difficulty", g) for g in data["difficulty"]}
features = {f["slug"]: term("trail_feature", f) for f in data["features"]}

media = {}
def image(path, alt):
    if path not in media:
        file = here.parent / path
        slug = file.stem
        found = call(f"media?slug={slug}")
        if found:
            media[path] = found[0]["id"]
        else:
            uploaded = call("media", "POST", file.read_bytes(), {
                "Content-Type": mimetypes.guess_type(file.name)[0] or "image/jpeg",
                "Content-Disposition": f'attachment; filename="{file.name}"'})
            call(f"media/{uploaded['id']}", "POST", {"alt_text": alt})
            media[path] = uploaded["id"]
    return media[path]


fells = {}
for fell in data["fells"]:
    fells[fell["slug"]] = find("fell", fell["slug"]) or call("fell", "POST", {
        "slug": fell["slug"], "title": fell["title"], "status": "publish", "valley": [valleys[fell["valley"]]],
        "acf": {"height_m": fell["height_m"], "grid_ref": fell["grid_ref"], "area": fell["area"]},
    })["id"]

wardens = {}
for warden in data["wardens"]:
    found = call(f"users?search={warden['username']}&context=edit")
    found = [u for u in found if u["username"] == warden["username"]]
    wardens[warden["username"]] = found[0]["id"] if found else call("users", "POST", {
        "username": warden["username"], "name": warden["name"], "email": f"{warden['username']}@example.org",
        "password": secrets.token_urlsafe(24), "roles": ["trail-warden"],
    })["id"]

created = 0
for copy in range(1, args.scale + 1):
    suffix_slug, suffix_title = ("", "") if copy == 1 else (f"-survey-{copy}", f", survey {copy}")
    trail_ids = {}
    for trail in data["trails"]:
        slug = trail["slug"] + suffix_slug
        existing = find("trail", slug)
        if existing:
            trail_ids[trail["slug"]] = existing
            continue
        acf = {key: trail[key] for key in ("distance_km", "ascent_m", "time_min_h", "time_max_h", "route_type")}
        acf.update({"start": trail["start"], "stages": trail["stages"], "winter_caution": trail["winter_note"] is not None})
        if trail["fells"]:  # SCF's REST schema refuses an empty relationship list
            acf["fells"] = [fells[f] for f in trail["fells"]]
        if trail["winter_note"]:
            acf["winter_note"] = trail["winter_note"]
        if trail["return_by"]:
            acf["return_by"] = trail["return_by"]
        trail_ids[trail["slug"]] = call("trail", "POST", {
            "slug": slug, "title": trail["title"] + suffix_title, "status": "publish",
            "excerpt": trail["excerpt"], "content": trail["content"],
            "featured_media": image(trail["image"], trail["alt"]),
            "valley": [valleys[trail["valley"]]], "difficulty": [grades[trail["difficulty"]]],
            "trail_feature": [features[f] for f in trail["features"]], "acf": acf,
        })["id"]
        created += 1

    for report in data["reports"]:
        slug = f"{report['trail']}{suffix_slug}-{report['checked_on']}"
        if find("trail_report", slug):
            continue
        acf = {"trail": trail_ids[report["trail"]], "checked_on": report["checked_on"].replace("-", ""),
               "status": report["status"], "note": report["note"]}
        if report["status"] != "clear":
            acf["issue"] = report["issue"]
        if report["status"] == "closed":
            acf["diversion"] = report["diversion"]
        title = next(t["title"] for t in data["trails"] if t["slug"] == report["trail"])
        call("trail_report", "POST", {"slug": slug, "title": f"{title}{suffix_title}, {report['checked_on']}", "status": "publish",
                                      "author": wardens[report["warden"]], "acf": acf})

print(f"Seeded: {len(valleys)} valleys, {len(fells)} fells, {created} new trails (scale {args.scale}), {len(wardens)} wardens.")
