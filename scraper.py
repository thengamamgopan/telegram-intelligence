"""
scraper/scraper.py — Reads target channels & watchwords from MySQL
pip install telethon mysql-connector-python python-dotenv schedule
"""
import os, asyncio, logging, re
from datetime import datetime, timezone
from dotenv import load_dotenv
import schedule, time
from telethon import TelegramClient
from telethon.tl.types import (MessageMediaPhoto, MessageMediaDocument,
                                MessageMediaVideo, MessageMediaAudio)
import mysql.connector

load_dotenv()
API_ID       = int(os.getenv("TG_API_ID",   "0"))
API_HASH     =     os.getenv("TG_API_HASH",  "")
PHONE        =     os.getenv("TG_PHONE",     "")
SESSION_NAME = "telegram_scraper_session"

DB_CONFIG = {
    "host":     os.getenv("DB_HOST",     "localhost"),
    "port":     int(os.getenv("DB_PORT", "3306")),
    "user":     os.getenv("DB_USER",     "root"),
    "password": os.getenv("DB_PASS",     ""),
    "database": os.getenv("DB_NAME",     "telegram_scraper"),
    "charset":  "utf8mb4",
    "use_unicode": True,
}

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    handlers=[logging.FileHandler("scraper.log", encoding="utf-8"),
              logging.StreamHandler()],
)
log = logging.getLogger(__name__)

# ── DB ────────────────────────────────────────────────────────
def get_db():
    return mysql.connector.connect(**DB_CONFIG)

def get_setting(db, key, default=""):
    c = db.cursor(dictionary=True)
    c.execute("SELECT `value` FROM settings WHERE `key`=%s", (key,))
    row = c.fetchone(); c.close()
    return row["value"] if row and row["value"] else default

def get_active_channels(db):
    """Returns list of channel usernames/IDs to scrape based on scrape_mode."""
    c = db.cursor(dictionary=True)
    mode = get_setting(db, "scrape_mode", "all_channels")
    if mode == "selected_only":
        c.execute("SELECT username, channel_id, title FROM channels WHERE scrape_enabled=1 AND is_active=1")
    else:
        c.execute("SELECT username, channel_id, title FROM channels WHERE is_active=1")
    rows = c.fetchall(); c.close()
    # Return username if available, else numeric channel_id
    targets = []
    for r in rows:
        targets.append((r["username"] or r["channel_id"], r["title"]))
    return targets

def get_active_watchwords(db):
    """Returns list of (word, id) for active watchwords."""
    c = db.cursor(dictionary=True)
    c.execute("SELECT id, word FROM watchwords WHERE is_active=1")
    rows = c.fetchall(); c.close()
    return rows  # [{"id":1, "word":"breaking"}, ...]

def detect_media(msg):
    if msg.media is None: return None, None
    if isinstance(msg.media, MessageMediaPhoto):    return "photo",    None
    if isinstance(msg.media, MessageMediaDocument):
        mime = getattr(msg.media.document, "mime_type", "")
        if "video" in mime: return "video", None
        if "audio" in mime: return "audio", None
        return "document", None
    return "other", None

def match_watchwords(text, watchwords):
    """Return comma-separated matched word IDs + list of words."""
    if not text or not watchwords: return "", []
    text_lower = text.lower()
    matched_ids, matched_words = [], []
    for w in watchwords:
        if re.search(r'\b' + re.escape(w["word"]) + r'\b', text_lower, re.IGNORECASE):
            matched_ids.append(str(w["id"]))
            matched_words.append(w["word"])
    return ",".join(matched_words), matched_words

def upsert_channel(cur, entity):
    ch_id    = entity.id
    username = getattr(entity, "username", None)
    title    = getattr(entity, "title",    None) or username or str(ch_id)
    desc     = getattr(entity, "about",    None) or ""
    members  = getattr(entity, "participants_count", 0) or 0
    cur.execute("""
        INSERT INTO channels (channel_id, username, title, description, member_count)
        VALUES (%s, %s, %s, %s, %s)
        ON DUPLICATE KEY UPDATE
          username=VALUES(username), title=VALUES(title),
          description=VALUES(description), member_count=VALUES(member_count),
          updated_at=NOW()
    """, (ch_id, username, title, desc, members))

def insert_msg(cur, row) -> bool:
    cur.execute("""
        INSERT IGNORE INTO messages
          (message_id, channel_id, channel_title, sender_id,
           sender_username, sender_name, message_text,
           media_type, media_url, views, forwards, replies,
           is_pinned, matched_keywords, message_date)
        VALUES
          (%(message_id)s, %(channel_id)s, %(channel_title)s, %(sender_id)s,
           %(sender_username)s, %(sender_name)s, %(message_text)s,
           %(media_type)s, %(media_url)s, %(views)s, %(forwards)s, %(replies)s,
           %(is_pinned)s, %(matched_keywords)s, %(message_date)s)
    """, row)
    return cur.rowcount > 0

def bump_watchword_count(cur, words_matched, watchwords_list):
    for w in watchwords_list:
        if w["word"] in words_matched:
            cur.execute("UPDATE watchwords SET match_count=match_count+1 WHERE word=%s", (w["word"],))

def log_scrape(cur, ch_id, ch_title, status, new_msgs=0, total=0, err=None, started=None, dur=None):
    cur.execute("""
        INSERT INTO scrape_log (channel_id, channel_title, status, messages_new,
                                messages_total, error_msg, duration_sec, started_at)
        VALUES (%s,%s,%s,%s,%s,%s,%s,%s)
    """, (ch_id, ch_title, status, new_msgs, total, err, dur, started))

# ── Scrape one target ─────────────────────────────────────────
async def scrape_one(client, target, db, watchwords, kw_mode):
    started = datetime.now(timezone.utc)
    cur = db.cursor(dictionary=True)
    new_cnt = total_cnt = 0
    ch_id = ch_title = None

    try:
        entity  = await client.get_entity(target)
        ch_id   = entity.id
        ch_title= getattr(entity, "title", None) or str(ch_id)
        upsert_channel(cur, entity); db.commit()

        history_limit = int(get_setting(db, "history_limit", "500"))
        log.info("Scraping: %s  [limit=%d, kw_mode=%s]", ch_title, history_limit, kw_mode)

        async for msg in client.iter_messages(entity, limit=history_limit):
            if not msg.message and not msg.media: continue
            total_cnt += 1

            media_type, media_url = detect_media(msg)
            kw_match_str, kw_words = match_watchwords(msg.message or "", watchwords)

            # Filter mode: skip messages without keyword matches
            if kw_mode == "filter" and watchwords and not kw_words:
                continue

            sender_id = sender_uname = sender_name = None
            if msg.sender:
                sender_id    = msg.sender.id
                sender_uname = getattr(msg.sender, "username", None)
                first = getattr(msg.sender, "first_name", "") or ""
                last  = getattr(msg.sender, "last_name",  "") or ""
                sender_name  = (first + " " + last).strip() or sender_uname

            row = {
                "message_id":      msg.id,
                "channel_id":      ch_id,
                "channel_title":   ch_title,
                "sender_id":       sender_id,
                "sender_username": sender_uname,
                "sender_name":     sender_name,
                "message_text":    msg.message or "",
                "media_type":      media_type,
                "media_url":       media_url,
                "views":           msg.views or 0,
                "forwards":        msg.forwards or 0,
                "replies":         msg.replies.replies if msg.replies else 0,
                "is_pinned":       int(msg.pinned),
                "matched_keywords":kw_match_str if kw_mode != "disabled" else "",
                "message_date":    msg.date.strftime("%Y-%m-%d %H:%M:%S"),
            }
            if insert_msg(cur, row):
                new_cnt += 1
                if kw_words:
                    bump_watchword_count(cur, kw_words, watchwords)

        db.commit()
        dur = (datetime.now(timezone.utc) - started).total_seconds()
        log_scrape(cur, ch_id, ch_title, "success", new_cnt, total_cnt, dur=dur, started=started)
        db.commit()
        log.info("  → %d new / %d scanned  (%.1fs)", new_cnt, total_cnt, dur)

    except Exception as e:
        db.rollback()
        log.error("Error scraping %s: %s", target, e)
        try:
            log_scrape(cur, ch_id, ch_title, "error", 0, 0, str(e)[:500], started)
            db.commit()
        except: pass
    finally:
        cur.close()

# ── Main run ──────────────────────────────────────────────────
async def run():
    log.info("=== Scraper run started ===")
    db = get_db()

    cur = db.cursor()
    cur.execute("UPDATE settings SET `value`=NOW() WHERE `key`='last_scrape'")
    db.commit(); cur.close()

    targets    = get_active_channels(db)
    watchwords = get_active_watchwords(db)
    kw_mode    = get_setting(db, "keyword_mode", "disabled")

    if not targets:
        log.warning("No channels configured. Add channels in the dashboard Configuration tab.")
        db.close(); return

    log.info("Targets: %d channels, %d watchwords, kw_mode=%s",
             len(targets), len(watchwords), kw_mode)

    async with TelegramClient(SESSION_NAME, API_ID, API_HASH) as client:
        await client.start(phone=PHONE)
        for target, title in targets:
            await scrape_one(client, target, db, watchwords, kw_mode)

    db.close()
    log.info("=== Run complete ===")

def job():
    asyncio.run(run())

if __name__ == "__main__":
    job()
    interval = 15
    try:
        db = get_db()
        interval = int(get_setting(db, "scrape_interval_minutes", "15"))
        db.close()
    except: pass
    schedule.every(interval).minutes.do(job)
    log.info("Scheduler: every %d minutes. Ctrl+C to stop.", interval)
    while True:
        schedule.run_pending()
        time.sleep(10)
