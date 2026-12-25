package dev.surfacephp.plugins.background_tasks;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.job.JobParameters;
import android.app.job.JobService;

public final class DeferredJob extends JobService {
    @Override public boolean onStartJob(JobParameters job) {
        int id = job.getJobId();
        getSharedPreferences("surface.jobs", 0).edit().putBoolean(Integer.toString(id), true).apply();
        String title = job.getExtras().getString("title", "");
        NotificationManager manager = getSystemService(NotificationManager.class);
        if (!title.isEmpty() && manager.areNotificationsEnabled()) {
            String channel = "surface.deferred";
            manager.createNotificationChannel(new NotificationChannel(channel, "Tasks", NotificationManager.IMPORTANCE_DEFAULT));
            manager.notify("surface.jobs", id, new Notification.Builder(this, channel)
                .setSmallIcon(android.R.drawable.ic_dialog_info).setContentTitle(title)
                .setContentText(job.getExtras().getString("body", "")).setAutoCancel(true).build());
        }
        return false;
    }

    @Override public boolean onStopJob(JobParameters job) { return false; }
}
