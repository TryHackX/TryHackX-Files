import time

from fastapi import HTTPException

from . import db, notifications


class DropBoxRefusal(HTTPException):
    pass


async def refuse_when_closed_or_full(cur, box_id: str, incoming_size: int, reservation_id: str) -> None:
    prefix = db._tables()
    await cur.execute(
        f"SELECT `expires_at`, `max_bytes`, `max_files`, `collection_id` FROM `{prefix}drop_boxes` WHERE `id` = %s", (box_id,)
    )
    box = await cur.fetchone()
    if not box or db.safe_int(box[0]) < int(time.time()):
        raise DropBoxRefusal(status_code=403, detail="This drop box is closed")
    await cur.execute(
        f"SELECT COALESCE(SUM(f.`size`), 0), COUNT(*) FROM `{prefix}collection_files` m "
        f"JOIN `{prefix}files` f ON f.`id` = m.`file_id` WHERE m.`collection_id` = %s", (box[3],)
    )
    used, files = await cur.fetchone()
    await cur.execute(
        f"SELECT COALESCE(SUM(`size`), 0), COUNT(*) FROM `{prefix}upload_storage_reservations` "
        f"WHERE `drop_box_id` = %s AND `id` <> %s", (box_id, reservation_id)
    )
    coming, running = await cur.fetchone()
    if db.safe_int(files) + db.safe_int(running) >= db.safe_int(box[2]):
        raise DropBoxRefusal(status_code=507, detail="This drop box takes no more files")
    if db.safe_int(used) + db.safe_int(coming) + incoming_size > db.safe_int(box[1]):
        raise DropBoxRefusal(status_code=507, detail="This drop box has no room for this file")


async def put_in(cur, box_id: str, file_id: str) -> None:
    prefix = db._tables()
    await cur.execute(
        f"SELECT c.`id` FROM `{prefix}drop_boxes` b JOIN `{prefix}collections` c ON c.`id` = b.`collection_id` "
        f"WHERE b.`id` = %s FOR UPDATE", (box_id,)
    )
    collection = await cur.fetchone()
    if not collection:
        return
    await cur.execute(
        f"SELECT COALESCE(MAX(`position`), -1) + 1 FROM `{prefix}collection_files` WHERE `collection_id` = %s", (collection[0],)
    )
    await cur.execute(
        f"INSERT INTO `{prefix}collection_files` (`collection_id`, `file_id`, `position`) VALUES (%s, %s, %s)",
        (collection[0], file_id, db.safe_int((await cur.fetchone())[0])),
    )


async def tell_owner(box_id: str) -> None:
    try:
        pool = await db.get_db_pool()
        prefix = db._tables()
        async with pool.acquire() as conn, conn.cursor() as cur:
            await cur.execute(f"SELECT `user_id`, `title` FROM `{prefix}drop_boxes` WHERE `id` = %s", (box_id,))
            box = await cur.fetchone()
            if box and await notifications.notification_allowed(cur, prefix, box[0], "drop.received"):
                await notifications.push_notification(
                    cur, prefix, box[0], "drop.received", str(box[1]), "/panel.php?tab=boxes", f"drop.received:{box_id}"
                )
    except Exception as exc:
        print(f"The owner of a drop box was not told: {type(exc).__name__}: {exc}")
