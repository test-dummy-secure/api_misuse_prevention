"""Worker entry point: consume authorized assessment jobs from Redis."""

from __future__ import annotations

import logging
import signal
import time
from types import FrameType

import redis

from .config import Settings, load_environment
from .publisher import ResultPublisher
from .runner import Runner

LOGGER = logging.getLogger("security_worker")


def _configure_logging(level: str) -> None:
    logging.basicConfig(
        level=getattr(logging, level.upper(), logging.INFO),
        format="%(asctime)s %(levelname)s %(name)s %(message)s",
    )


def _install_signal_handlers(state: dict[str, bool]) -> None:
    def stop(_signum: int, _frame: FrameType | None) -> None:
        state["running"] = False
        LOGGER.info("shutdown requested; finishing the current job before exit")

    for name in ("SIGTERM", "SIGINT", "SIGBREAK"):
        candidate = getattr(signal, name, None)
        if candidate is None:
            continue
        try:
            signal.signal(candidate, stop)
        except (OSError, ValueError):
            continue


def main() -> int:
    load_environment()
    settings = Settings.from_env()
    _configure_logging(settings.log_level)

    LOGGER.info(
        "starting security worker queue=%s delivery=%s tls_verify=%s",
        settings.jobs_queue,
        settings.result_delivery,
        settings.verify_tls,
    )
    if settings.http_delivery_requested and not settings.http_delivery_enabled:
        LOGGER.warning(
            "HTTP delivery was requested but its URL/token is incomplete; "
            "Redis delivery will be used when configured"
        )

    try:
        client = redis.Redis.from_url(
            settings.redis_url,
            decode_responses=True,
            socket_connect_timeout=settings.request_connect_timeout_seconds,
            socket_timeout=settings.blpop_timeout_seconds + 10,
            health_check_interval=30,
        )
        client.ping()
    except Exception as exc:
        LOGGER.error("cannot connect to Redis: %s", type(exc).__name__)
        return 1

    runner = Runner(settings, redis_client=client, logger=LOGGER)
    publisher = ResultPublisher(settings, redis_client=client, logger=LOGGER)

    state = {"running": True}
    _install_signal_handlers(state)

    LOGGER.info("worker ready")
    try:
        while state["running"]:
            try:
                item = client.blpop(
                    settings.jobs_queue, timeout=settings.blpop_timeout_seconds
                )
            except redis.RedisError as exc:
                if not state["running"]:
                    break
                LOGGER.error("redis queue read failed: %s", type(exc).__name__)
                time.sleep(2)
                continue
            except Exception as exc:
                if not state["running"]:
                    break
                LOGGER.error("unexpected queue read failure: %s", type(exc).__name__)
                time.sleep(2)
                continue

            if not item:
                continue

            _queue, raw_payload = item
            try:
                results = runner.process_payload(raw_payload)
            except Exception as exc:
                # The runner handles expected failures; this is a last-resort guard
                # so one malformed job cannot terminate the worker.
                LOGGER.error("unhandled job processing error: %s", type(exc).__name__)
                continue

            if not results:
                continue

            for result in results if isinstance(results, list) else [results]:
                publisher.publish(result)
    except KeyboardInterrupt:
        LOGGER.info("interrupted; exiting")
    finally:
        try:
            client.close()
        except Exception:
            pass

    LOGGER.info("worker stopped")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
