"""Use the existing Fastmini fiCompress encoder for the internal TYPO3 pilot."""
import base64
import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile

WORKER = Path.home() / "projects" / "fiCompress" / "ficompress.py"
TARGET = "/var/www/d56_0/html/customers/typo3-test/vendor/bin/typo3"
COMMAND = ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=8", "udmedia-d56",
           "/usr/bin/php8.4", TARGET, "ficms-media:compress"]


def run() -> None:
    raw = subprocess.check_output(COMMAND + ["claim"], timeout=35)
    job = json.loads(raw)
    if not job:
        return
    args = [str(int(job["job"])), str(int(job["claim"]))]
    try:
        extension = job["extension"].lower()
        if extension not in {"jpg", "jpeg", "png", "webp", "avif"}:
            raise ValueError("Unsupported source")
        contents = base64.b64decode(job["bytes"], validate=True)
        if hashlib.sha256(contents).hexdigest() != job["sha256"]:
            raise ValueError("Source checksum mismatch")
        spec = importlib.util.spec_from_file_location("ficompress", WORKER)
        worker = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(worker)
        with tempfile.TemporaryDirectory(prefix="ficompress-typo3-") as directory:
            source = Path(directory) / ("source." + extension)
            target = Path(directory) / "optimized.avif"
            source.write_bytes(contents)
            worker.image_output(source, target, "avif")
            with target.open("rb") as result:
                subprocess.run(COMMAND + ["finish"] + args, stdin=result, check=True, timeout=40)
        print(f"fiCompress TYPO3 job {args[0]} processed")
    except Exception:
        subprocess.run(COMMAND + ["fail"] + args, check=False, timeout=15)
        raise


if __name__ == "__main__":
    run()
