r"""
Store Camera starter: lets "Start program" on saifsys (Operations -> Store Camera) open
store_camera.bat on this laptop.

A web page cannot start a program here, so this small program waits in the background:
every 30 seconds it asks saifsys whether someone pressed "Start program". When they did,
and store_camera.py is not already running, it opens store_camera.bat in its own window.

Run install_store_camera_starter.bat once: it puts this in Windows' Startup (so it runs
after every sign-in) and starts it now. Uses config.ini next to this file, the same
saifsys_url and camera_key as store_camera.py. Needs nothing installed besides Python.
"""

import configparser
import json
import os
import socket
import subprocess
import sys
import time
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
ASK_EVERY = 30      # seconds between asking saifsys
ONE_ONLY_PORT = 47631  # held while running, so a second starter stops at once


def log(msg):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), msg, flush=True)


def load_config():
    path = os.path.join(HERE, "config.ini")
    if not os.path.exists(path):
        sys.exit("config.ini is missing. Copy config.example.ini to config.ini and fill it in.")
    cfg = configparser.ConfigParser()
    cfg.read(path, encoding="utf-8")
    c = cfg["camera"]
    s = cfg["store_camera"] if cfg.has_section("store_camera") else {}
    # The same choice as store_camera.py: [store_camera] saifsys_url and camera_key win when set.
    return {
        "saifsys_url": ((s.get("saifsys_url", "") or "").strip() or c.get("saifsys_url")).rstrip("/"),
        "camera_key": (s.get("camera_key", "") or "").strip() or c.get("camera_key"),
    }


def ask(cfg, done=False):
    """Should the program be started? done: tell saifsys it has been."""
    url = f"{cfg['saifsys_url']}/api/store_camera.php?action=starter" + ("&done=1" if done else "")
    req = urllib.request.Request(url, headers={"X-Camera-Key": cfg["camera_key"], "User-Agent": "store-camera-starter/1"})
    with urllib.request.urlopen(req, timeout=20) as r:
        return bool(json.loads(r.read().decode() or "{}").get("start"))


def program_running():
    """Is store_camera.py running on this laptop (started here or by a double-click)?"""
    try:
        out = subprocess.run(
            ["powershell", "-NoProfile", "-Command",
             "Get-CimInstance Win32_Process -Filter \"name like 'py%'\" | ForEach-Object { $_.CommandLine }"],
            capture_output=True, text=True, timeout=30, creationflags=subprocess.CREATE_NO_WINDOW).stdout
    except Exception as e:
        log(f"Could not look at the running programs ({e}); starting anyway.")
        return False
    return any("store_camera.py" in line for line in out.splitlines())


def start_program():
    subprocess.Popen(["cmd", "/c", os.path.join(HERE, "store_camera.bat")], cwd=HERE,
                     creationflags=subprocess.CREATE_NEW_CONSOLE)


def main():
    lock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    try:
        lock.bind(("127.0.0.1", ONE_ONLY_PORT))
    except OSError:
        sys.exit("The Store Camera starter is already running.")
    cfg = load_config()
    log(f"Store Camera starter: waiting for \"Start program\" on {cfg['saifsys_url']}. Leave this window minimised.")
    failing = False
    while True:
        try:
            if ask(cfg):
                if program_running():
                    log("Start asked: the program is already running.")
                else:
                    log("Start asked: opening store_camera.bat.")
                    start_program()
                ask(cfg, done=True)
            if failing:
                log("saifsys is answering again.")
            failing = False
        except Exception as e:
            if not failing:
                log(f"Could not reach saifsys ({e}); trying again every {ASK_EVERY} seconds.")
            failing = True
        time.sleep(ASK_EVERY)


if __name__ == "__main__":
    main()
