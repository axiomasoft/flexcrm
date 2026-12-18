"""Проверка каталога API и синтетических примеров без HTTP и базы."""
import hashlib
import json
import re
import sys
from collections import Counter
from pathlib import Path
from uuid import UUID, uuid5


CONTRACTS = Path(__file__).resolve().parent
PLAN = CONTRACTS.parents[1]
REPO = PLAN.parents[1]
PLACEHOLDER = re.compile(r"\{([^}]+)\}")
CATALOG_ROW = re.compile(r"^\| \[F[0-9.]+\]")
ROUTE = re.compile(r"`([A-Z]+) (\S+)` · `([^`]+)`")
HANDLER = re.compile(r"\b[A-Z][A-Za-z0-9]*(?:Action|Query|Controller|Handler)\b")


def read_json(path):
    def unique_keys(pairs):
        values = {}
        for key, value in pairs:
            if key in values:
                raise ValueError(f"{path}: duplicate JSON key {key}")
            values[key] = value
        return values

    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_keys)


def path_shape(path):
    return PLACEHOLDER.sub("{}", path.strip("/"))


def route_key(method, path):
    return method, path_shape(path)


def handler_names(text):
    return set(HANDLER.findall(text))


def matching_handler(fixture, documented):
    return fixture in re.findall(r"`([^`]+)`", documented) or bool(handler_names(fixture) & handler_names(documented))


def check_fixtures(phase, rows, document, cards, errors):
    examples = {}
    for example in document["examples"]:
        key = example["method"], example["path"]
        if key in examples:
            errors.append(f"{phase}: duplicate fixture {key}")
        examples[key] = example

    for key, (card_ids, state, operation, owner, handler, dto) in rows.items():
        example = examples.pop(key, None)
        if example is None:
            if state != "Б":
                errors.append(f"{phase} {operation}: missing fixture for {state}")
            continue

        label = f"{phase} {operation}"
        expected_cards = [{"id": card, "file": cards[card]["file"]} for card in card_ids]
        if example["cards"] != expected_cards:
            errors.append(f"{label}: card references differ")
        if (example["status"], example["operationId"], example["owner"]) != (state, operation, owner):
            errors.append(f"{label}: state, operationId or owner differs")
        if not matching_handler(example["handler"], handler):
            errors.append(f"{label}: handler differs")
        request = example["request"]
        if set(PLACEHOLDER.findall(key[1])) != set(request.get("pathParams", {})):
            errors.append(f"{label}: wrong path parameters")
        if key[0] == "GET" and "body" in request:
            errors.append(f"{label}: GET fixture supplies a request body")
        response = example["response"]
        status = response.get("status", 200 if "responseDelta" in response else 0)
        if not isinstance(status, int) or not 200 <= status < 300:
            errors.append(f"{label}: missing successful response")
        declared_codes = {int(code) for code in re.findall(r"\b20[01426]\b", dto)}
        if "status" in response and declared_codes and status not in declared_codes:
            errors.append(f"{label}: success status differs from documented DTO")
        if status == 204 and "body" in response:
            errors.append(f"{label}: 204 must omit body")
        if state == "Б":
            continue

        negative = example.get("negativeExamples", [])
        errors_for_operation = [case for case in negative if 400 <= case["expected"].get("status", 0) < 600]
        if not errors_for_operation:
            errors.append(f"{label}: expected at least one error fixture")
        for outcome in negative:
            expected = outcome["expected"]
            status = expected.get("status", 0)
            if not (400 <= status < 600 or 200 <= status < 300 and len(expected) > 1):
                errors.append(f"{label}: filtering check needs an explicit expected projection")
        key_header = request.get("headers", {}).get("Idempotency-Key")
        if key_header is not None:
            try:
                UUID(key_header)
            except ValueError:
                errors.append(f"{label}: non-UUID fixture Idempotency-Key")
        for outcome in negative:
            if not outcome["scenario"].startswith("same-key-"):
                continue
            replay_key = outcome.get("requestChange", {}).get("headers", {}).get("Idempotency-Key", key_header)
            if outcome["expected"]["status"] != 409 or replay_key != key_header:
                errors.append(f"{label}: conflicting payload must reuse its key and expect 409")

    for key in examples:
        errors.append(f"{phase}: fixture without catalog row {key}")
    return len(document["examples"])


def check_cross_cell(documents, errors):
    cases = documents["interapp.json"]["examples"]
    by_id = {case["operationId"]: case for case in cases if case.get("operationId")}
    if len(by_id) != sum(bool(case.get("operationId")) for case in cases):
        errors.append("interapp: duplicate operation ID")
    reference = by_id["messenger.channels.read_message_reference"]
    reverse = by_id["tasks.messages.task_links"]
    if (reference["method"], reference["path"], reverse["method"], reverse["path"]) != (
        "POST", "/internal/v1/messenger/read-message-reference", "POST", "/internal/v1/tasks/message-links"
    ):
        errors.append("interapp: inconsistent task origin Wire routes")
    message = reference["payload"]
    grant = reference["expected"]["body"]
    links = reverse["payload"]
    if message != grant["source"] or message != links["source"] or grant["accessEpoch"] != links["accessEpoch"]:
        errors.append("interapp: forward and reverse message references differ")
    for field in ("channelId", "messageId"):
        UUID(message[field])
    if (set(message) != {"kind", "space", "channelId", "messageId"} or message["kind"] != "message"
            or message["space"] not in ("messenger", "entity_discussions")
            or any(type(grant[k]) is not int or grant[k] < 1 for k in ("accessEpoch", "principalAccessEpoch", "roleRevision"))):
        errors.append("interapp: invalid message reference or access version")
    page = reverse["expected"]["body"]
    if (set(page) != {"data", "next_cursor"} or not 1 <= len(page["data"]) <= 10
            or any(set(row) != {"taskId"} for row in page["data"])
            or reverse["expected"]["afterRevokeProjection"] != {"data": [], "next_cursor": None}):
        errors.append("interapp: invalid visible task projection")
    for row in page["data"]:
        UUID(row["taskId"])
    evidence = by_id["files.signing.evidence.record"]
    if evidence["expected"]["status"] != 200 or evidence["expected"]["unconfirmed"]["status"] != 503 or evidence["expected"]["unconfirmed"]["advanceParty"]:
        errors.append("interapp: Files requires a durable receipt before success")
    if int(evidence["expected"]["unconfirmed"]["headers"].get("Retry-After", 0)) <= 0:
        errors.append("interapp: missing positive Retry-After")
    verify = by_id["workflows.signing.safe_access.check_batch"]["verifyVariant"]
    signed = {x["operationId"]: x for x in documents["signing-wire.json"]["examples"]}
    op = next(x for x in documents["F09.json"]["examples"] if x["operationId"] == "files.signing.evidence.read")
    outcomes = {x["scenario"]: x["expected"] for x in op["negativeExamples"]}
    subject = verify["payload"]["checks"][0]
    if (verify != signed["workflows.signing.safe_access.check_batch"]["verifyVariant"]
            or verify["payload"]["action"] != "verify" or verify["consumer"] != op["operationId"]
            or verify["expected"] != {"allowed":200,"denied":404,"unavailable":503,"disclosedOnFailure":[]}
            or subject["sourceRef"] != op["response"]["body"]["sourceRef"]
            or subject["sourceDigest"] != op["response"]["body"]["sourceDigest"]
            or subject["envelopeRef"] != evidence["payload"]["envelopeRef"]
            or subject["partyId"] != evidence["payload"]["partyRef"]
            or op["request"]["pathParams"]["id"] != evidence["expected"]["body"]["evidenceRef"]):
        errors.append("evidence: direct read must verify the exact subject at Workflows")
    for case, status in [("workflows-party-revoked-files-acl-current",404),("workflows-verify-unavailable",503)]:
        if outcomes[case]["status"] != status or outcomes[case]["exposesEvidence"]:
            errors.append(f"evidence: {case} must protect the evidence")
    payload = evidence["payload"]
    lookup = by_id["files.signing.evidence.status"]
    fields = ("operationId", "envelopeRef", "attemptRef", "receiptRef")
    if any(payload[field] != lookup["payload"][field] for field in fields):
        errors.append("interapp: evidence lookup must reuse original references")
    canonical = json.dumps(payload, sort_keys=True, ensure_ascii=False, separators=(",", ":"))
    if hashlib.sha256(canonical.encode()).hexdigest() != evidence["input_digest"]:
        errors.append("interapp: signing evidence input digest differs from its fixture payload")
    if any(evidence["authorizationFixture"]["claims"].get(k) != v for k, v in payload.items()):
        errors.append("interapp: signing grant scope differs from evidence request")
    source, _, submit, event, record, advance = documents["operations.json"]["examples"]
    if any(source["source"][field] != message[field] for field in ("space", "channelId", "messageId")):
        errors.append("operations: message reference differs from Wire fixture")
    if submit["operation_id"] != event["operation_id"] or submit["expected"]["first"]["attempt_no"] != event["attempt_no"]:
        errors.append("operations: submitted attempt and its event must correlate")
    if record["input_digest"] != evidence["input_digest"] or record["expected"]["evidence_ref"] != advance["evidence_ref"]:
        errors.append("operations: evidence and workflow transition must correlate")
    if record["expected"]["party_write_count"] != 0:
        errors.append("operations: Files evidence fixture must not change Workflows parties")

    pointer = by_id["files.nodes.resolve_pointer_wire"]
    retention = by_id["files.revisions.retain"]
    if (pointer["expected"]["retentionChanged"] or "operationId" in pointer["payload"]
            or retention["expected"]["readWithoutEditStatus"] != 403
            or retention["expected"]["changedDigestStatus"] != 409
            or not retention["expected"]["sameKeySameReceipt"]
            or any(pointer["payload"][field] != retention["payload"][field]
                   for field in ("nodeId", "revisionId", "purpose"))
            or retention["payload"]["operationId"] != retention["expected"]["body"]["operationId"]):
        errors.append("interapp: pointer read and signed retention must be separate, correlated operations")
    if set(retention["coverage"].values()) != {"FileOperations::setRevisionRetention", "DocumentOperations::setRetention"}:
        errors.append("interapp: retention must cover both Vaulter revision kinds")

    check_project_scope(by_id, errors)


def check_project_scope(cases, errors):
    messenger = cases["messenger.spaces.ensure_project_space"]
    files = cases["files.drives.ensure_entity_drive"]
    feed = cases["feed.groups.ensure_project_group"]
    read = cases["projects.workspace.read_write_scope"]
    project = messenger["payload"]["projectId"]
    account = messenger["context"]["accountId"]
    company = messenger["context"]["companyId"]
    if UUID(feed["expected"]["body"]["groupId"]).version != 7 or feed["expected"]["body"]["groupId"] != feed["expected"]["repeatOtherAuthorizedActorGroupId"] or feed["expected"]["concurrentEnsureGroupCount"] != 1:
        errors.append("interapp: Feed must preserve a single UUIDv7 binding")
    drive_seed = f"{account}:{company}:entity_drive:projects.project:{project}"
    drive_refs = files["expected"]["body"]
    channel = messenger["expected"]["body"]["channelId"]
    group = feed["expected"]["body"]["groupId"]

    UUID(channel)
    if (messenger["expected"]["newActorSameChannelId"] != channel
            or not messenger["expected"]["chatomCreatedWithRoster"]
            or messenger["expected"]["storedChannelScope"] != {
                "kind": "team_private", "visibility": "company_private", "projectId": project,
            }):
        errors.append("interapp: Messenger must return and reuse the actual Chatom channel")
    for ref, namespace, seed in ((drive_refs["drive_id"], "d417", drive_seed),
                                 (drive_refs["root_node_id"], "f007", drive_seed)):
        if str(uuid5(UUID(f"018f1500-0000-7000-8000-00000000{namespace}"), seed)) != ref:
            errors.append("interapp: provision receipt does not match the live deterministic resource ID")

    if (files["payload"]["entity_id"] != project or files["payload"]["profile"] != "crm_entity"
            or files["payload"]["entity_type"] != "projects.project" or feed["payload"]["projectId"] != project):
        errors.append("interapp: provision payloads refer to different project bindings")

    actions = [
        ("feed", group, "project.feed.publish", read["feedVariant"]["payload"]),
        ("messenger", channel, "project.channel.send", read["payload"]),
        ("files", drive_refs["drive_id"], "project.drive.write", read["filesVariant"]["payload"]),
    ]
    for cell, resource, action, scope in actions:
        caller = read["context"]["caller"] if cell == "messenger" else read[f"{cell}Variant"]["caller"]
        fence = cases[f"{cell}.projects.fence"]
        if caller != cell or fence["context"]["audience"] != cell or fence["context"]["caller"] != "crm":
            errors.append(f"interapp: {cell} wrong caller or audience")

        target = fence["payload"]
        receipt = fence["expected"]["body"]
        if (scope["action"] != action or scope["resourceId"] != resource or scope["projectId"] != project
                or target["nextEpoch"] <= scope["expectedEpoch"] or target["nextEpoch"] != receipt["appliedEpoch"]
                or any(target[field] != receipt[field] for field in ("operationId", "resourceId", "projectId"))
                or target["projectId"] != project or target["resourceId"] != resource
                or fence["expected"]["staleWriterEffects"] != 0):
            errors.append(f"interapp: {cell} scope, fence and receipt disagree")
    expected = read["expected"]
    if (expected["pendingFenceBody"]["writable"] or expected["wrongCallerStatus"] != 403
            or expected["withoutExpectedEpochBody"] != expected["body"]):
        errors.append("interapp: a pending fence and a wrong caller must block project writes")
    actions = expected["projectChannelActionsAfterFence"]
    if (set(actions) != {f"project.channel.{action}" for action in ("edit", "delete", "react", "membership")}
            or any(result != {"usedOldConfirmedEpochStatus": 409, "writes": 0} for result in actions.values())):
        errors.append("interapp: all F2.5 project channel actions must reject an expired project fence")
    files_fence = cases["files.projects.fence"]["expected"]
    if (files_fence["writerRole"] != "office_files_worker" or files_fence["aclMirrorWrites"] != 0
            or not files_fence["deferredWriteRequiresNewRead"]):
        errors.append("interapp: Files barrier belongs to the worker and deferred writes need a fresh project scope")


def check_review_cases(documents, errors):
    project_examples = {case["operationId"]: case for case in documents["F02.json"]["examples"]}
    for action in ("update", "delete", "change_membership"):
        project = project_examples[f"projects.project.{action}"]
        delayed = next(case for case in project["negativeExamples"] if case["scenario"] == "project-fence-awaits-owner-receipt")
        if (delayed["expected"]["status"] != 503 or delayed["expected"]["newWritesAllowed"]
                or "Retry-After" not in delayed["expected"]["headers"]):
            errors.append(f"F02: {action} must fail closed while waiting for the project fence")

    feed_examples = {case["operationId"]: case for case in documents["F05.json"]["examples"]}
    poll = feed_examples["feed.polls.close"]
    valid_state = poll["request"]["body"]["expectedState"]
    probes = {case["scenario"]: case for case in poll["negativeExamples"]}
    invalid_dto = probes["closed-is-not-a-valid-expected-state"]
    stale_resource = probes["stale-resource-version-with-new-intention"]
    if (valid_state != "open"
            or invalid_dto["requestChange"]["body"]["expectedState"] != "closed"
            or invalid_dto["expected"]["status"] != 422
            or stale_resource["requestChange"]["body"]["expectedState"] != valid_state
            or stale_resource["expected"]["status"] != 409):
        errors.append("F05: distinguish the DTO error from the close-poll state conflict")
    if stale_resource["requestChange"]["headers"]["Idempotency-Key"] == poll["request"]["headers"]["Idempotency-Key"]:
        errors.append("F05: close-poll state conflict needs a fresh intention")

    audiences = feed_examples["publishFeedPost"]["audienceCases"]
    targets = {"company.feed": 2, "holding.feed": 0, "dept.feed": 1, "group.feed": 1}
    if len(audiences) != 4 or {v["body"]["surface"] for v in audiences} != targets.keys():
        errors.append("F05: expected all four audiences on the two-user fixture")
    for entry in audiences:
        body, refusal = entry["body"], entry["beforeFirstWrite"]
        surface, target = body["surface"], body["target_id"]
        expected_host = {"company.feed": f"company:{entry['companyId']}",
                         "holding.feed": f"holding:{entry['accountId']}",
                         "dept.feed": f"department:{target}",
                         "group.feed": f"group:{entry['companyId']}:{target}"}
        if (not entry["originCompanyId"] or entry["companyId"] not in (None, entry["originCompanyId"])
                or entry["originCompanyId"] == entry["accountId"]
                or entry["expected"]["targets"] != targets.get(surface)
                or entry["expected"]["packageHost"] != expected_host.get(surface)
                or (surface == "holding.feed") != (entry["mode"] == "holding_all" and entry["companyId"] is None)
                or (surface == "dept.feed") != ("department_path" in body)
                or body["requires_ack"] != bool(targets.get(surface))
                or refusal["hostPosts"] or refusal["packageCalls"]
                or refusal["status"] != (422 if surface == "holding.feed" else 403)):
            errors.append(f"F05: incorrect publication credentials or recipient count for {surface}")
    publication = feed_examples["publishFeedPost"]["workerScenarios"]
    if {case["scope"]["scopeKind"] for case in publication} != {"company", "holding"}:
        errors.append("F05: publication recovery must cover company and holding")
    for case in publication:
        scope, principal, result = (case[field] for field in ("scope", "packagePrincipal", "expected"))
        if ((scope["companyId"] is None) != (scope["scopeKind"] == "holding")
                or scope["surface"] != f"{scope['scopeKind']}.feed"
                or scope["targetId"] != (scope["companyId"] or scope["accountId"])
                or not scope["originCompanyId"] or scope["companyId"] not in (None, scope["originCompanyId"])
                or scope["originCompanyId"] == scope["accountId"]
                or result["otherVisibleCompany"] != {"claimedRows": 0, "statusVisible": False, "newEffects": 0}
                or scope["mode"] != ("holding_all" if scope["scopeKind"] == "holding" else "scoped")
                or set(case["processDeathPoints"]) != {"after-202-before-first-claim", "after-SocKit-before-host-commit"}
                or principal != {"actorRef": "service:feed-publisher", "actorKind": "service",
                                 "onBehalfOf": f"user:{case['initiatingActorId']}"}
                or case["socKitCommandKey"] != case["canonicalPostId"]
                or result["firstSocKitCaller"] != "scoped-worker"
                or not result["recoveringWorkerReusesPrincipal"] or not result["lookupBeforeRetry"]
                or any(result[k] != 1 for k in ("packageReceipts", "hostPosts", "subjectBindings", "outboxEvents"))
                or result["wrongScope"]["additionalSocKitCalls"] != 0
                or not result["receiptLookupRequiresPublicationAuthorization"]
                or result["receiptLookupDenied"] != {"state": "uncertain", "automaticSocKitWrites": 0}
                or result["revokedBeforeFirstCall"]["socKitCalls"] != 0
                or result["revokedAfterUnknownEffect"]["automaticSocKitCalls"] != 0
                or result["revokedAfterUnknownEffect"]["postVisible"]):
            errors.append(f"F05: invalid delegated publication recovery fixture for {scope['scopeKind']}")

    sales_examples = {case["operationId"]: case for case in documents["F07.json"]["examples"]}
    segment = sales_examples["crm.marketing.segments.read"]
    requested_version = segment["request"]["query"]["version"]
    if (segment["response"]["status"] != 200
            or segment["response"]["body"]["version"] != requested_version
            or any(case["expected"]["status"] == 409 for case in segment["negativeExamples"])):
        errors.append("F07: reading an existing historical segment revision does not perform CAS")

    release = sales_examples["commerce.order_inventory.command"]
    probes = {case["scenario"]: case["expected"] for case in release["negativeExamples"]}
    if (probes["stale-resource-version-with-new-intention"]["status"] != 409
            or probes["concurrent-shipment-changes-remaining-demand"]["operationState"] != "failed"
            or probes["package-outcome-is-ambiguous-after-timeout"]["operationState"] != "uncertain"):
        errors.append("F07: form version, stock conflict and uncertain release must stay distinct")

    signing_examples = {case["operationId"]: case for case in documents["F09.json"]["examples"]}
    profile = signing_examples["workflows.signing.profiles.create"]
    current_version = profile["request"]["body"]["expectedVersion"]
    stale = next(case for case in profile["negativeExamples"] if case["scenario"] == "stale-resource-version-with-new-intention")
    if (profile["response"]["body"]["profileVersion"] != current_version + 1
            or stale["requestChange"]["body"]["expectedVersion"] >= current_version
            or stale["expected"]["status"] != 409
            or stale["requestChange"]["headers"]["Idempotency-Key"] == profile["request"]["headers"]["Idempotency-Key"]):
        errors.append("F09: profile rotation and stale-version probe must compare the previous version")


def check_openapi_snapshot(document, bindings, errors):
    cells = tuple(cell for cell in bindings if cell != "crm-local")
    for path, contract in document["contracts"].items():
        owner = contract["owner"]
        expected_cells = cells if owner is None else (owner,)
        for operation in contract["operations"]:
            key = route_key(operation["method"], operation["path"])
            registered = [cell for cell in expected_cells if key in bindings[cell]]
            others = [cell for cell in cells if cell not in registered and key in bindings[cell]]
            if operation["registration"] != registered or operation["otherCells"] != others:
                errors.append(f"{path}: inconsistent route drift for {key}")


def main():
    cards = {card["id"]: card for card in read_json(PLAN / "phases/tasks.json")}
    documents = {path.name: read_json(path) for path in sorted(CONTRACTS.glob("*.json"))}
    runtime = documents["route-list.json"]["routes"]
    bindings = {
        cell: {route_key(method, row["uri"]) for row in rows for method in row["method"].split("|")}
        for cell, rows in runtime.items()
    }
    source_handlers = {
        path.stem for folder in ("apps", "modules") for path in (REPO / folder).rglob("*.php")
        if "vendor" not in path.relative_to(REPO).parts
    }
    write_handlers = {
        card_id: {Path(entry["path"]).stem for entry in card["writeSet"] if entry["path"].endswith(".php")}
        for card_id, card in cards.items()
    }
    api = PLAN / "specs/api"
    api_docs = sorted(api.glob("F[0-9][0-9].md"))
    errors = []
    counts = Counter()
    check_openapi_snapshot(documents["openapi-route-drift.json"], bindings, errors)
    seen = set()
    for path in api_docs:
        rows = {}
        for line in path.read_text(encoding="utf-8").splitlines():
            if not CATALOG_ROW.match(line):
                continue
            card_cell, route_cell, owner_cell, dto, _ = line[2:-2].split(" | ", 4)
            card_ids = re.findall(r"\[(F[0-9.]+)\]", card_cell)
            state = card_cell.rsplit(" · ", 1)[1]
            method, route, operation = ROUTE.fullmatch(route_cell).groups()
            owner, handler = owner_cell.split(" · ", 1)
            cell = owner.split("/", 1)[0]
            key = cell, *route_key(method, route)
            if any(card_id not in cards for card_id in card_ids):
                errors.append(f"{path.name} {operation}: unknown card")
            if key in seen:
                errors.append(f"{path.name} {operation}: duplicate method and route under {cell}")
            seen.add(key)
            rows[method, route] = card_ids, state, operation, owner, handler, dto
            counts[state] += 1
            if state not in ("Б", "Б+", "П") or ((key[1], key[2]) in bindings[cell]) != state.startswith("Б"):
                errors.append(f"{path.name} {operation}: status {state} contradicts Laravel snapshot")
            if state in ("Б+", "П"):
                declared = set().union(*(write_handlers[card] for card in card_ids))
                missing = handler_names(handler) - source_handlers - declared
                if missing:
                    errors.append(f"{path.name} {operation}: handlers outside linked write sets {sorted(missing)}")
        counts["examples"] += check_fixtures(path.stem, rows, documents[f"{path.stem}.json"], cards, errors)

    for name in ("ROUTES.md", "S04-operations.md", *[str(p.relative_to(PLAN / "specs")) for p in sorted(api.glob("*.md"))]):
        path = PLAN / "specs" / name
        for target in re.findall(r"\[[^]]+\]\(([^)]+)\)", path.read_text(encoding="utf-8")):
            if target.startswith("#") or "://" in target:
                continue
            counts["links"] += 1
            if not (path.parent / target.split("#", 1)[0]).exists():
                errors.append(f"{name}: broken link {target}")

    counts["jsonFiles"] = len(documents)
    check_cross_cell(documents, errors)
    check_review_cases(documents, errors)
    if errors:
        print("\n".join(errors), file=sys.stderr)
        return 1
    print(json.dumps(counts, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
