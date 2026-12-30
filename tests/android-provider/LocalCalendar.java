package dev.surfacephp.fixture;

import android.app.Activity;
import android.content.ContentValues;
import android.content.ContentUris;
import android.content.Intent;
import android.database.Cursor;
import android.net.Uri;
import android.os.Bundle;
import android.provider.CalendarContract;
import android.provider.CalendarContract.Calendars;
import android.provider.CalendarContract.Events;
import android.util.Log;
import android.widget.Button;

public final class LocalCalendar extends Activity {
    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        if (Intent.ACTION_INSERT.equals(getIntent().getAction())) {
            Intent intent = getIntent();
            if (!Events.CONTENT_URI.equals(intent.getData())) throw new IllegalArgumentException();
            ContentValues event = new ContentValues();
            event.put(Events.CALENDAR_ID, getPreferences(0).getLong("calendar", -1));
            event.put(Events.TITLE, intent.getStringExtra(Events.TITLE));
            event.put(Events.DTSTART, intent.getLongExtra(CalendarContract.EXTRA_EVENT_BEGIN_TIME, -1));
            event.put(Events.DTEND, intent.getLongExtra(CalendarContract.EXTRA_EVENT_END_TIME, -1));
            event.put(Events.EVENT_TIMEZONE, "UTC");
            Button save = new Button(this);
            save.setAllCaps(false);
            save.setText("Save " + event.getAsString(Events.TITLE));
            save.setOnClickListener(view -> {
                Uri saved = getContentResolver().insert(Events.CONTENT_URI, event);
                if (saved != null) setResult(RESULT_OK, new Intent().setData(saved));
                finish();
            });
            setContentView(save);
            return;
        } else if (getIntent().getBooleanExtra("verify", false) || getIntent().getBooleanExtra("verifyEmpty", false)) {
            try (Cursor rows = getContentResolver().query(Events.CONTENT_URI,
                    new String[]{Events.DTSTART, Events.DTEND, Events.TITLE},
                    "deleted=0 AND account_name=? AND calendar_id=?",
                    new String[]{"fixture@example.test", Long.toString(getPreferences(0).getLong("calendar", -1))}, null)) {
                if (getIntent().getBooleanExtra("verifyEmpty", false)) {
                    Log.i("SurfaceFixture", "cancelled rows " + rows.getCount());
                } else if (rows.getCount() == 1 && rows.moveToFirst() && "Surface Meeting".equals(rows.getString(2))) {
                    Log.i("SurfaceFixture", "saved " + rows.getLong(0) + " " + rows.getLong(1));
                }
            }
        } else {
            Uri uri = Calendars.CONTENT_URI.buildUpon()
                .appendQueryParameter(CalendarContract.CALLER_IS_SYNCADAPTER, "true")
                .appendQueryParameter(Calendars.ACCOUNT_NAME, "fixture@example.test")
                .appendQueryParameter(Calendars.ACCOUNT_TYPE, CalendarContract.ACCOUNT_TYPE_LOCAL).build();
            ContentValues values = new ContentValues();
            values.put(Calendars.ACCOUNT_NAME, "fixture@example.test");
            values.put(Calendars.ACCOUNT_TYPE, CalendarContract.ACCOUNT_TYPE_LOCAL);
            values.put(Calendars.NAME, "Fixture");
            values.put(Calendars.CALENDAR_DISPLAY_NAME, "Fixture");
            values.put(Calendars.OWNER_ACCOUNT, "fixture@example.test");
            values.put(Calendars.IS_PRIMARY, 1);
            values.put(Calendars.CALENDAR_TIME_ZONE, "UTC");
            values.put(Calendars.CALENDAR_ACCESS_LEVEL, Calendars.CAL_ACCESS_OWNER);
            values.put(Calendars.CALENDAR_COLOR, 0xff2255aa);
            values.put(Calendars.VISIBLE, 1);
            values.put(Calendars.SYNC_EVENTS, 1);
            long id = ContentUris.parseId(getContentResolver().insert(uri, values));
            getPreferences(0).edit().putLong("calendar", id).commit();
        }
        finish();
    }
}
