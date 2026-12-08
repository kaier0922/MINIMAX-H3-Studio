#!/usr/bin/env python3
"""Mirror ComfyUI progress events for H3 Studio's authenticated task UI."""
import asyncio
import json
import os
import sys
import tempfile
import time
from urllib.parse import urlsplit, urlunsplit, urlencode

import aiohttp


PROMPT_CLIENT_ID = "h3studio"
STATE_PATH = os.environ.get("H3STUDIO_PROGRESS_FILE", "")


def websocket_url(base_url: str) -> str:
    parsed = urlsplit(base_url)
    scheme = "wss" if parsed.scheme == "https" else "ws"
    return urlunsplit((scheme, parsed.netloc, "/ws", urlencode({"clientId": PROMPT_CLIENT_ID}), ""))


def store_event(event: dict, state: dict) -> bool:
    kind = event.get("type")
    data = event.get("data") or {}
    prompt_id = data.get("prompt_id")
    if not prompt_id:
        return False
    item = state.setdefault(str(prompt_id), {})
    item["updated_at"] = int(time.time())
    if kind == "execution_start":
        item.update({"mode": "executing", "node": None, "value": 0, "max": 0, "node_started_at": int(time.time())})
    elif kind == "executing":
        node = data.get("node")
        if node != item.get("node"):
            item["node_started_at"] = int(time.time())
        item.update({"mode": "finished" if node is None else "executing", "node": node, "value": 0, "max": 0})
    elif kind == "progress":
        node = data.get("node", item.get("node"))
        if node != item.get("node"):
            item["node_started_at"] = int(time.time())
        item.update({
            "mode": "progress",
            "node": node,
            "value": max(0, int(data.get("value", 0))),
            "max": max(0, int(data.get("max", 0))),
        })
    else:
        return False
    return True


def write_state(state: dict) -> None:
    if not STATE_PATH:
        return
    cutoff = int(time.time()) - 86400
    for key in list(state):
        if int(state[key].get("updated_at", 0)) < cutoff:
            del state[key]
    directory = os.path.dirname(STATE_PATH)
    os.makedirs(directory, mode=0o770, exist_ok=True)
    fd, temp_path = tempfile.mkstemp(prefix=".comfy-progress-", dir=directory)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as out:
            json.dump(state, out, separators=(",", ":"))
        os.replace(temp_path, STATE_PATH)
    finally:
        if os.path.exists(temp_path):
            os.unlink(temp_path)


async def run(base_url: str) -> None:
    state = {}
    url = websocket_url(base_url)
    delay = 2
    timeout = aiohttp.ClientTimeout(total=None, connect=10, sock_read=None)
    while True:
        try:
            async with aiohttp.ClientSession(timeout=timeout) as session:
                async with session.ws_connect(url, heartbeat=30, max_msg_size=0) as ws:
                    delay = 2
                    async for message in ws:
                        if message.type != aiohttp.WSMsgType.TEXT:
                            continue
                        try:
                            event = json.loads(message.data)
                        except (TypeError, ValueError):
                            continue
                        if store_event(event, state):
                            write_state(state)
        except asyncio.CancelledError:
            raise
        except Exception as exc:
            print("ComfyUI progress websocket reconnect:", type(exc).__name__, str(exc), flush=True)
            await asyncio.sleep(delay)
            delay = min(delay * 2, 30)


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("usage: comfy-progress-collector.py COMFYUI_URL STATE_PATH")
    STATE_PATH = sys.argv[2]
    asyncio.run(run(sys.argv[1]))
