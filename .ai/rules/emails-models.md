---
paths:
  - 'app/{Actions/Emails,Models}/**'
---

# Emails Models

## Enrich tracking without retaining raw IP
Derive country/region/city and ASN during tracking capture. ASN always comes from the local DB-IP Lite MMDB file. Geography comes from Cloudflare's visitor location headers when tracking.geolocation.cloudflare.enabled is on, otherwise (or when they are missing) from DB-IP Lite. Read those headers only through ReadCloudflareLocation, which requires a trusted proxy, because clients can forge them. Never persist the raw IP: retain only its keyed hash and derived facts. Missing or unreadable databases must fail open. Geo fields are immutable event payload; add geo aggregates and UI only after classification rules are settled, and include DB-IP attribution in any UI.
