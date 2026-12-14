"""Run the Wasabi integration suite against an isolated loopback S3 server."""

import logging
import os
from pathlib import Path
import subprocess
import tempfile

import boto3
from moto.server import ThreadedMotoServer


logging.getLogger("werkzeug").setLevel(logging.WARNING)
server = ThreadedMotoServer(ip_address="127.0.0.1", port=0, verbose=False)
server.start()
try:
    host, port = server.get_host_and_port()
    s3 = boto3.client(
        "s3",
        endpoint_url=f"http://{host}:{port}",
        region_name="eu-west-1",
        aws_access_key_id="test",
        aws_secret_access_key="test",
    )
    s3.create_bucket(
        Bucket="capsule-test",
        CreateBucketConfiguration={"LocationConstraint": "eu-west-1"},
    )
    result = subprocess.run(
        ["php", "vendor/bin/phpunit", "tests/Integration/WasabiStorageTest.php"],
        cwd=Path(__file__).resolve().parents[2],
        env={
            **os.environ,
            # The restore path rejects symlinks, including macOS's /var alias.
            "TMPDIR": str(Path(tempfile.gettempdir()).resolve()),
            "CAPSULE_WASABI_TEST_MODE": "local",
            "CAPSULE_WASABI_TEST_PORT": str(port),
        },
    )
    raise SystemExit(result.returncode)
finally:
    server.stop()
